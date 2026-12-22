<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\User\Metadata;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Services\LiveFileRegistrar;
use App\MediaManager\PlexmatchWarnings;
use App\MediaServer\Plexmatch\PlexmatchNoLine;
use App\MediaServer\Plexmatch\PlexmatchRefusal;
use App\MediaServer\Plexmatch\PlexmatchResult;
use App\MediaServer\Plexmatch\PlexmatchRun;
use App\MediaServer\Plexmatch\PlexmatchRunFactory;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Execution\History\OutcomeTally;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\User\Metadata\WritePlexmatchFiles;
use App\Web\Presenters\TaskResultPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\RunsTheBatchEngine;

/**
 * What a run of Write .plexmatch Files says of a series it writes no file for, through the batch
 * engine: a series that needs none is not blocked in the run's line, in its tabs, or for Retry
 * Blocked, and a series the task could not judge is.
 */
final class WritePlexmatchSeriesResultTest extends TestCase
{
    use RunsTheBatchEngine;

    /** @return iterable<string, array{PlexmatchResult, TaskMonitorTab, string}> the series' answer, the tab it ends in, and the run's line */
    public static function answers(): iterable
    {
        yield 'every file at its own number' => [PlexmatchResult::refused(PlexmatchRefusal::OrderFits, 'TMDB Aired'), TaskMonitorTab::Unchanged, '1 .plexmatch file processed; no changes needed'];
        yield 'no sure episode' => [PlexmatchResult::refused(PlexmatchRefusal::NoLines, 'TMDB Aired')->withNoLine(PlexmatchNoLine::Unsure), TaskMonitorTab::Skipped, 'Nothing checked; 1 .plexmatch file skipped'];
        yield 'files nobody can judge' => [PlexmatchResult::refused(PlexmatchRefusal::NotKnown, 'TMDB Aired'), TaskMonitorTab::Blocked, '1 .plexmatch file blocked'];
    }

    #[DataProvider('answers')]
    public function testTheRunSaysBlockedOnlyOfASeriesTheTaskCouldNotDo(PlexmatchResult $answer, TaskMonitorTab $tab, string $line): void
    {
        $this->library(['Show/Season 01/S01E01.mkv', 'Show/Season 01/S01E02.mkv']);

        $this->runTask($this->task($answer), ['batch_mode' => BatchMode::TITLE]);

        $units = OutcomeTally::fromStored($this->db()->querySingle('SELECT unit_counts_json FROM jobs WHERE id = ' . self::JOB));
        self::assertSame(1, $units->of($tab), 'The series.');
        self::assertSame($tab === TaskMonitorTab::Blocked ? 1 : 0, $units->of(TaskMonitorTab::Blocked));

        $history = $this->service(TaskFileHistoryRepository::class);
        $counts = $history->getTabCountsForJob(self::JOB, WritePlexmatchFiles::class);
        self::assertTrue($counts->isSuccess(), $counts->getMessage());
        self::assertSame(2, $counts->getValue()[$tab->value], 'Its two files.');
        self::assertSame($tab === TaskMonitorTab::Blocked ? 2 : 0, $counts->getValue()[TaskMonitorTab::Blocked->value]);

        $retried = $history->getBlockedFilePathsForJob(self::JOB, WritePlexmatchFiles::class);
        self::assertTrue($retried->isSuccess(), $retried->getMessage());
        self::assertCount($tab === TaskMonitorTab::Blocked ? 2 : 0, $retried->getValue(), 'What Retry Blocked runs again.');

        $this->db()->exec("UPDATE jobs SET status = 'completed' WHERE id = " . self::JOB);
        $job = $this->service(TaskJobRepository::class)->getById(self::JOB);
        self::assertTrue($job->isSuccess(), $job->getMessage());
        $definition = (new TaskRegistry())->forClass(WritePlexmatchFiles::class);
        self::assertNotNull($definition);
        self::assertSame($line, $this->service(TaskResultPresenter::class)->summaryForJob($job->getValue(), $definition->getResultProfile(), $definition->getResultWording()));
    }

    private function task(PlexmatchResult $answer): WritePlexmatchFiles
    {
        $run = self::createStub(PlexmatchRun::class);
        $run->method('write')->willReturn($answer);
        $runs = self::createStub(PlexmatchRunFactory::class);
        $runs->method('create')->willReturn(Result::successWithObject($run));

        return new WritePlexmatchFiles(
            $this->service(Config::class),
            $this->service(LoggerInterface::class),
            $this->service(ResultHandler::class),
            $this->service(TitlePathResolver::class),
            $runs,
            self::createStub(PlexmatchWarnings::class),
            new TaskRunOptions(),
            self::createStub(LiveFileRegistrar::class),
        );
    }
}
