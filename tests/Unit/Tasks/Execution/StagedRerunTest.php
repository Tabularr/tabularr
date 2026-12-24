<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Tasks\Execution\EditDryRunOptions;
use App\Tasks\Execution\History\JobSettingsRepository;
use App\Tasks\Execution\Models\RunSettingSource;
use App\Tasks\Execution\RepeatedRunOptions;
use App\Tasks\Execution\StagedRerun;
use App\Tasks\Execution\TaskFirstScanGate;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputDecisions;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\TaskKeys;

/**
 * Run Again with Other Options runs a staged row's task again over its original, with the options
 * of the run that staged it under the person's changes, and names the rows the run replaces so
 * the staging skip lets their files through. A split stopped while it installed has its original
 * put back first, because the run needs the original where it was.
 */
final class StagedRerunTest extends TestCase
{
    use AssertsResults;

    /** @var list<array<string, mixed>> */
    private array $launches = [];

    /** @var list<array<mixed>> The staged IDs of each reject, as StagedOutputDecisions received them. */
    private array $rejected = [];

    private bool $rejectFails = false;

    /** The Finished Output the task had by default when the staging run started. */
    private string $defaultThen = 'install';

    /** @var array<string, int> */
    private array $libraryFiles = ['/tv/Show S01E01-E02.mkv' => 40, '/tv/Movie part1.mkv' => 41, '/tv/Movie part2.mkv' => 42, '/tv/a.mkv' => 43];

    /** @var array<int, true> */
    private array $beingAccepted = [];

    /** @var list<array{id: int, name: string}> The libraries whose first scan has not finished, as the first-scan gate reads them. */
    private array $firstScanPending = [];

    public function testTheFormOpensOnTheStagingRunsOptionsAndTheOriginals(): void
    {
        $form = self::assertSucceeded($this->rerun([$this->row(4, SplitMultiEpisodeFile::class, '/tv/Show S01E01-E02.mkv')])->form([4]));

        self::assertSame([4], $form['staged_ids']);
        self::assertSame(TaskKeys::of(SplitMultiEpisodeFile::class), $form['task_key']);
        self::assertSame(['type' => 'file', 'path' => '/tv/Show S01E01-E02.mkv', 'id' => 40], $form['targets'][0]);
        self::assertSame('always-wait', $form['options']['finished_output']);
        self::assertFalse($form['options']['dry_run']);
    }

    /** A run that held its task's default Finished Output follows the setting when it runs again. */
    public function testARunThatHeldTheDefaultFollowsTheSettingAgain(): void
    {
        $this->defaultThen = 'always-wait';
        $rerun = $this->rerun([$this->row(4, SplitMultiEpisodeFile::class, '/tv/Show S01E01-E02.mkv')]);

        self::assertArrayNotHasKey('finished_output', self::assertSucceeded($rerun->form([4]))['options']);
        self::assertSucceeded($rerun->launch([4], []));
        self::assertIsArray($this->launches[0]['options']);
        self::assertArrayNotHasKey('finished_output', $this->launches[0]['options']);
    }

    public function testALaunchNamesTheRowsItReplacesAndKeepsThePersonsOptions(): void
    {
        $rerun = $this->rerun([$this->row(4, SplitMultiEpisodeFile::class, '/tv/Show S01E01-E02.mkv')]);

        self::assertSucceeded($rerun->launch([4], ['finished_output' => 'install']));

        self::assertCount(1, $this->launches);
        $launch = $this->launches[0];
        self::assertSame([4], $launch[TaskJob::REPLACES_STAGED_OPTION]);
        self::assertSame(['/tv/Show S01E01-E02.mkv'], $launch['target_paths']);
        self::assertSame('install', self::at($launch, 'options', 'finished_output'));
        self::assertSame(12, self::at($launch, 'options', 'cut_search_window_seconds'));
        self::assertSame('manual', $launch['origin']);
        self::assertArrayNotHasKey('plan', $launch);
        self::assertSame([], $this->rejected, 'A row that waits is replaced only once the new output exists.');
    }

    public function testAJoinRunsAgainOverEveryPartTheLibraryHolds(): void
    {
        $row = new StagedOutput(5, 3, TaskKeys::of(JoinVideoParts::class), 40, '/tv/Movie part1.mkv', 8, 1, [
            new StagedFile('/tv/Movie part2.mkv', '/trash/Movie part2.mkv', StagedFileRole::Archive),
            new StagedFile('/tv/Movie part2.en.srt', '/trash/Movie part2.en.srt', StagedFileRole::Archive),
        ], 4, '2026-12-01 10:00:00');

        self::assertSucceeded($this->rerun([$row])->launch([5], []));

        self::assertSame(['/tv/Movie part1.mkv', '/tv/Movie part2.mkv'], $this->launches[0]['target_paths']);
    }

    public function testASplitRunsAgainOverItsVideoAloneAndNotTheSubtitleItArchives(): void
    {
        $row = new StagedOutput(4, 3, TaskKeys::of(SplitMultiEpisodeFile::class), 40, '/tv/Show S01E01-E02.mkv', 8, 1, [
            new StagedFile('/tv/Show S01E01-E02.mkv', '/trash/Show S01E01-E02.mkv', StagedFileRole::Archive),
            new StagedFile('/tv/Show S01E01-E02.en.srt', '/trash/Show S01E01-E02.en.srt', StagedFileRole::Archive),
        ], 4, '2026-12-01 10:00:00');
        $this->libraryFiles['/tv/Show S01E01-E02.en.srt'] = 44;

        $form = self::assertSucceeded($this->rerun([$row])->form([4]));

        self::assertSame(['/tv/Show S01E01-E02.mkv'], array_column($form['targets'], 'path'));
    }

    public function testAStoppedSplitHasItsOriginalPutBackBeforeTheRun(): void
    {
        $stopped = $this->row(4, SplitMultiEpisodeFile::class, '/tv/Show S01E01-E02.mkv', StagedOutputRepository::INSTALL_UNFINISHED);

        self::assertSucceeded($this->rerun([$stopped])->launch([4], [], [], ['version' => 1, 'entries' => []]));

        self::assertSame([[4]], $this->rejected);
        self::assertSame([], $this->launches[0][TaskJob::REPLACES_STAGED_OPTION]);
        self::assertSame(['version' => 1, 'entries' => []], $this->launches[0]['plan']);
    }

    /**
     * A launch that first asks the first-scan question starts nothing, so a stopped split keeps its
     * row until the person answers Run Anyway, which then puts its original back and runs it.
     * Before, the row was rejected for the question, and Run Anyway found no row to run again.
     */
    public function testAStoppedSplitKeepsItsRowWhileTheFirstScanQuestionWaits(): void
    {
        $this->firstScanPending = [['id' => 1, 'name' => 'TV']];
        $stopped = $this->row(4, SplitMultiEpisodeFile::class, '/tv/Show S01E01-E02.mkv', StagedOutputRepository::INSTALL_UNFINISHED);
        $rerun = $this->rerun([$stopped]);

        $asked = self::assertSucceeded($rerun->launch([4], []));

        self::assertSame([], $this->rejected, 'Nothing is rejected while the question waits.');
        self::assertSame(0, self::at($asked, 'job_id'));
        self::assertIsArray(self::at($asked, 'first_scan_notice'));
        self::assertSame([], $this->launches);

        self::assertSucceeded($rerun->launch([4], [], firstScanAcknowledged: true));

        self::assertSame([[4]], $this->rejected);
        self::assertCount(1, $this->launches);
    }

    public function testAnOriginalThatCannotComeBackStartsNoRun(): void
    {
        $this->rejectFails = true;
        $stopped = $this->row(4, SplitMultiEpisodeFile::class, '/tv/Show S01E01-E02.mkv', StagedOutputRepository::INSTALL_UNFINISHED);

        $result = $this->rerun([$stopped])->launch([4], []);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('could not be put back from the trash', $result->getMessage());
        self::assertSame([], $this->launches);
    }

    public function testRowsOfTwoTasksAreRefused(): void
    {
        $result = $this->rerun([
            $this->row(4, SplitMultiEpisodeFile::class, '/tv/a.mkv'),
            $this->row(5, ConvertToMkv::class, '/tv/b.mp4'),
        ])->form([4, 5]);

        self::assertTrue($result->isFailure());
        self::assertSame(NameMark::fromStars('*Run Again with Other Options* runs one task, and the chosen files wait for 2 tasks. Choose the files of one task.'), $result->getMessage());
    }

    public function testARowBeingInstalledIsRefused(): void
    {
        $this->beingAccepted = [4 => true];

        $result = $this->rerun([$this->row(4, SplitMultiEpisodeFile::class, '/tv/a.mkv')])->launch([4], []);

        self::assertTrue($result->isFailure());
        self::assertSame('a.mkv is being installed now, so it cannot be run again.', $result->getMessage());
        self::assertSame([], $this->launches);
    }

    public function testRowsAlreadyDecidedAreRefused(): void
    {
        $result = $this->rerun([])->form([4]);

        self::assertTrue($result->isFailure());
        self::assertSame(NameMark::fromStars('This file no longer waits in *Staged Files*, because it was accepted or rejected.'), $result->getMessage());
    }

    /** @param class-string $taskClass */
    private function row(int $id, string $taskClass, string $source, ?string $reason = null): StagedOutput
    {
        return new StagedOutput($id, 3, TaskKeys::of($taskClass), 40, $source, 8, 1, [
            new StagedFile($source, '/trash/' . basename($source), StagedFileRole::Archive),
        ], 4, '2026-12-01 10:00:00', reviewReason: $reason);
    }

    /** @param list<StagedOutput> $rows */
    private function rerun(array $rows): StagedRerun
    {
        $staged = self::createStub(StagedOutputRepository::class);
        $staged->method('findMany')->willReturnCallback(static fn(array $ids): Result => Result::successWithArray(
            array_values(array_filter($rows, static fn(StagedOutput $row): bool => in_array($row->id, $ids, true))),
        ));
        $staged->method('idsBeingAccepted')->willReturnCallback(fn(): Result => Result::successWithArray($this->beingAccepted));
        $decisions = self::createStub(StagedOutputDecisions::class);
        $decisions->method('reject')->willReturnCallback(function (array $ids): Result {
            if ($this->rejectFails) {
                return Result::fileSystemFailure('The trash folder refused the move.');
            }
            $this->rejected[] = $ids;

            return Result::successWithInt(count($ids));
        });
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 3,
            'task_key' => $rows[0]->taskKey ?? TaskKeys::of(SplitMultiEpisodeFile::class),
            'status' => 'completed',
            'trigger_source' => 'schedule',
            'origin' => 'schedule',
            'target_paths_json' => json_encode(['/tv']),
            'options_json' => json_encode(['finished_output' => 'always-wait', 'cut_search_window_seconds' => 12, TaskJob::REPLACES_STAGED_OPTION => [1]]),
        ]));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject($job));
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $input): Result {
            $launch = [];
            foreach ($input as $key => $value) {
                $launch[(string) $key] = $value;
            }
            $this->launches[] = $launch;

            return Result::successWithArray(['job_id' => 99]);
        });
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findLiveFileIdsByPaths')->willReturnCallback(fn(array $paths): Result => Result::successWithArray(
            array_intersect_key($this->libraryFiles, array_flip(array_filter($paths, is_string(...)))),
        ));

        $gate = self::createStub(TaskFirstScanGate::class);
        $gate->method('pendingLibraries')->willReturnCallback(fn(): array => $this->firstScanPending);

        return new StagedRerun($staged, $decisions, $jobs, new TaskRegistry(), $handler, $files, self::createStub(EditDryRunOptions::class), self::createStub(ResultHandler::class), $gate, new RepeatedRunOptions(new TaskRegistry(), $this->jobSettings(), self::createStub(ResultHandler::class)));
    }

    /** The defaults the staging run recorded. */
    private function jobSettings(): JobSettingsRepository
    {
        $settings = self::createStub(JobSettingsRepository::class);
        $settings->method('forJob')->willReturn(Result::successWithArray(['finished_output' => ['value' => $this->defaultThen, 'source' => RunSettingSource::Settings]]));

        return $settings;
    }

    /** The value at `$path` inside `$value`, asserting that each step on the way is an array. */
    private static function at(mixed $value, int|string ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            $value = $value[$key] ?? null;
        }

        return $value;
    }
}
