<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\DryRunFoundFiles;
use App\Tasks\Execution\History\DryRunLeftOutRows;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Housekeeping\TaskResultRetention;
use App\Tasks\Jobs\TaskJob;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * What a finished dry run offers as Run for Real on the files it found: nothing while it works,
 * after it ran for real, or when it found nothing, the button held back once the task history
 * cleared the files it would take or when every row is unchecked, and otherwise the count in the
 * task's own unit.
 */
final class DryRunFoundFilesTest extends TestCase
{
    use AssertsResults;

    private const int NOW = 1_800_000_000;

    /** @var array{files: list<int>, units: list<int>} */
    private array $leftOut = ['files' => [], 'units' => []];

    public function testOnlyAFinishedDryRunThatFoundFilesAndHasNoRealRunOffersThem(): void
    {
        $found = $this->found(['files' => 4, 'units' => 0]);

        self::assertSame(4, $found->offerFor(self::job('completed', wouldChange: 3, failed: 1), false, self::NOW)?->count);
        self::assertNull($found->offerFor(self::job('running', wouldChange: 3), false, self::NOW));
        self::assertNull($found->offerFor(self::job('completed', wouldChange: 3), true, self::NOW));
        self::assertNull($found->offerFor(self::job('completed'), false, self::NOW), 'A dry run that found nothing offers every file alone.');
        self::assertNull($found->offerFor(self::job('completed', wouldChange: 3, dryRun: false), false, self::NOW));
    }

    /** A run that reports by title counts its titles, as its list does. */
    public function testATitleRunCountsItsTitles(): void
    {
        $offer = $this->found(['files' => 40, 'units' => 5])->offerFor(self::job('completed', wouldChange: 40, unit: 'title'), false, self::NOW);

        self::assertSame(5, $offer?->count);
        self::assertTrue($offer->runs());
    }

    /**
     * The result prune clears every row, so the button says so. The prune of skipped and
     * unchanged files clears the files a dry run put off, so a dry run that put files off says so
     * then too, and one that put none off still runs.
     */
    public function testAClearedListHoldsTheButtonBackWithItsDays(): void
    {
        $found = $this->found(['files' => 4, 'units' => 0], ageDays: 30, noopDays: 7);
        $tenDaysAgo = date('Y-m-d H:i:s', self::NOW - 10 * 86400);
        $fortyDaysAgo = date('Y-m-d H:i:s', self::NOW - 40 * 86400);

        self::assertSame(30, $found->offerFor(self::job('completed', wouldChange: 3, finishedAt: $fortyDaysAgo), false, self::NOW)?->clearedDays);
        self::assertSame(7, $found->offerFor(self::job('completed', wouldChange: 3, deferred: 1, finishedAt: $tenDaysAgo), false, self::NOW)?->clearedDays);
        self::assertTrue($found->offerFor(self::job('completed', wouldChange: 3, finishedAt: $tenDaysAgo), false, self::NOW)?->runs());
        self::assertTrue($found->filesFor(self::job('completed', wouldChange: 3, finishedAt: $fortyDaysAgo), self::NOW)->isFailure());
    }

    /** With every row unchecked the button says to check one, and with nothing left out and nothing counted it is not offered. */
    public function testEveryRowUncheckedHoldsTheButtonBack(): void
    {
        $this->leftOut = ['files' => [3, 4], 'units' => []];
        $offer = $this->found(['files' => 0, 'units' => 0])->offerFor(self::job('completed', wouldChange: 2), false, self::NOW);

        self::assertTrue($offer?->noneChecked);
        self::assertFalse($offer->runs());

        $this->leftOut = ['files' => [], 'units' => []];
        self::assertNull($this->found(['files' => 0, 'units' => 0])->offerFor(self::job('completed', wouldChange: 2), false, self::NOW));
    }

    /** A finished dry run that ran for real, or one still working, refuses a choice of its files. */
    public function testOnlyAFinishedDryRunWithoutARealRunTakesAChoice(): void
    {
        $found = $this->found(['files' => 1, 'units' => 0]);

        self::assertSucceeded($found->choose(self::job('completed', wouldChange: 1), false, 3, false, true));
        self::assertTrue($found->choose(self::job('completed', wouldChange: 1), true, 3, false, true)->isFailure());
        self::assertTrue($found->choose(self::job('running', wouldChange: 1), false, 3, false, true)->isFailure());
    }

    /** @param array{files: int, units: int} $counts */
    private function found(array $counts, int $ageDays = 30, int $noopDays = 30): DryRunFoundFiles
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('foundCountsOfDryRun')->willReturn(Result::successWithArray($counts));
        $history->method('foundFilesOfDryRun')->willReturn(Result::successWithArray([]));
        $rows = self::createStub(DryRunLeftOutRows::class);
        $rows->method('of')->willReturnCallback(fn(): Result => Result::successWithArray($this->leftOut));
        $rows->method('choose')->willReturn(Result::successWithInt(1));
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturn(true);
        $config->method('settingInt')->willReturnCallback(static fn(string $key): int => $key === 'tasks.prune.noop_age_days' ? $noopDays : $ageDays);

        return new DryRunFoundFiles($history, $rows, new TaskResultRetention($config), self::createStub(ResultHandler::class));
    }

    private static function job(string $status, int $wouldChange = 0, int $failed = 0, int $deferred = 0, bool $dryRun = true, string $unit = 'file', ?string $finishedAt = null): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow([
            'id' => 7,
            'task_key' => 'x',
            'status' => $status,
            'options_json' => json_encode(['dry_run' => $dryRun]),
            'report_unit' => $unit,
            'result_would_change' => $wouldChange,
            'result_failed' => $failed,
            'result_deferred' => $deferred,
            'finished_at' => $finishedAt ?? date('Y-m-d H:i:s', self::NOW - 3600),
        ]));
    }
}
