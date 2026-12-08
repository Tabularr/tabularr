<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFetch;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\System\FetchOtherOrdersSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\TaskKeys;

/**
 * Fetch Other Orders goes through every series whose orders are missing, a page at a time, on
 * each provider that is connected, and says how many series it fetched, from which providers, and
 * in how many requests. A provider that ends the run leaves the rest for the next one.
 */
final class FetchOtherOrdersSystemTaskTest extends TestCase
{
    /** @var list<string> the pages asked for, as `scheme after` */
    private array $asked = [];

    /** @var list<string> the progress lines */
    private array $lines = [];

    public function testItPagesThroughEveryProviderAndSaysWhatItFetched(): void
    {
        $pages = [
            'tmdb 0'  => ['last' => 40, 'series' => 2, 'fetched' => [20, 40], 'requests' => 6, 'stopped' => false],
            'tmdb 40' => ['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false],
            'tvdb 0'  => ['last' => 70, 'series' => 3, 'fetched' => [40, 50, 70], 'requests' => 9, 'stopped' => false],
            'tvdb 70' => ['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false],
        ];
        $ran = $this->runTask($pages, ['tmdb' => 2, 'tvdb' => 3]);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['tmdb 0', 'tmdb 40', 'tvdb 0', 'tvdb 70'], $this->asked);
        self::assertSame('Tabularr fetched the episode orders of 4 series from TMDB and TVDB, in 15 requests.', $ran->getMessage(), 'A series both providers answered for counts once.');
        self::assertSame(['Asking TMDB for the orders of 2 of 2 series…', 'Asking TVDB for the orders of 3 of 3 series…'], $this->lines);
        self::assertInstanceOf(SystemTaskOutcome::class, $ran->getValue());
    }

    public function testARunWithNothingMissingSaysSo(): void
    {
        $ran = $this->runTask(['tmdb 0' => ['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false], 'tvdb 0' => ['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false]], []);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame('Every series holds the episode orders its metadata providers offer, so nothing was fetched.', $ran->getMessage());
    }

    public function testAProviderThatEndsTheRunLeavesTheRestForTheNextOne(): void
    {
        $ran = $this->runTask([
            'tmdb 0' => ['last' => 40, 'series' => 2, 'fetched' => [40], 'requests' => 6, 'stopped' => true],
            'tvdb 0' => ['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false],
        ], ['tmdb' => 9]);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['tmdb 0', 'tvdb 0'], $this->asked, 'TMDB is not asked again after it ended the run, and TVDB still is.');
        self::assertSame('Tabularr fetched the episode orders of 1 series from TMDB, in 6 requests. TMDB ended the run before every series was asked, so the next run fetches the rest.', $ran->getMessage());
    }

    /**
     * @param array<string, array{last: int, series: int, fetched: list<int>, requests: int, stopped: bool}> $pages
     * @param array<string, int> $missing
     * @return Result<mixed>
     */
    private function runTask(array $pages, array $missing): Result
    {
        $fetch = self::createStub(EpisodeOrderFetch::class);
        $fetch->method('available')->willReturn(true);
        $fetch->method('availableFor')->willReturn(true);
        $fetch->method('countMissing')->willReturnCallback(static fn(ExternalIdScheme $scheme): int => $missing[$scheme->value] ?? 0);
        $fetch->method('fetchMissingPage')->willReturnCallback(function (ExternalIdScheme $scheme, int $after) use ($pages): Result {
            $key = $scheme->value . ' ' . $after;
            $this->asked[] = $key;

            return Result::successWithArray($pages[$key] ?? ['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false]);
        });
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent, string $message): void {
            $this->lines[] = $message;
        });
        $task = new FetchOtherOrdersSystemTask($fetch, new TaskDeadline(new SettableMonotonicClock()), new ResultHandler(self::createStub(LoggerInterface::class)));

        return $task->execute(new TaskExecutionContext(9, TaskKeys::of(FetchOtherOrdersSystemTask::class), [], [], null), $reporter);
    }
}
