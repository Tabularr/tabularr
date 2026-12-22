<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionReach;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFetch;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\System\FetchOtherOrdersOwed;
use App\Tasks\System\FetchOtherOrdersSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\Connections\ConnectionReaches;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;

/**
 * Fetch Other Orders goes through every series whose orders are missing, a page at a time, on
 * each provider that is connected, and says how many series it fetched, from which providers, and
 * in how many requests. A provider that ends the run leaves the rest for the next one, and one
 * that did not answer is named with why in the sentence that leads the message.
 */
final class FetchOtherOrdersSystemTaskTest extends TestCase
{
    /** @var list<string> the pages asked for, as `scheme after` */
    private array $asked = [];

    /** @var list<string> the progress lines */
    private array $lines = [];

    /** @var list<string> what the run wrote of the run an update owed */
    private array $owedWrites = [];

    /** @var array<string, int> the series that still wait for an answer after the run, by provider */
    private array $awaiting = [];

    /** Whether an update owes the library this run. */
    private bool $owed = true;

    public function testItPagesThroughEveryProviderAndSaysWhatItFetched(): void
    {
        $pages = [
            'tmdb 0'  => ['last' => 40, 'series' => 2, 'fetched' => [20, 40], 'requests' => 6, 'stopped' => false, 'failure' => null],
            'tmdb 40' => ['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false, 'failure' => null],
            'tvdb 0'  => ['last' => 70, 'series' => 3, 'fetched' => [40, 50, 70], 'requests' => 9, 'stopped' => false, 'failure' => null],
            'tvdb 70' => ['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false, 'failure' => null],
        ];
        $ran = $this->runTask($pages, ['tmdb' => 2, 'tvdb' => 3]);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['tmdb 0', 'tmdb 40', 'tvdb 0', 'tvdb 70'], $this->asked);
        self::assertSame('Tabularr asked TMDB and TVDB for the episode orders in 15 requests. 4 series fetched.', $ran->getMessage(), 'A series both providers answered for counts once.');
        self::assertSame(['Asking TMDB for the orders of 2 of 2 series…', 'Asking TVDB for the orders of 3 of 3 series…'], $this->lines);
        self::assertInstanceOf(SystemTaskOutcome::class, $ran->getValue());
    }

    /**
     * m496a: a run that reaches its end settles the run an update owed, so the task is not started
     * by itself again, and a run its time limit stopped leaves it owed, so the next run fetches the
     * rest.
     */
    public function testARunThatReachesItsEndSettlesTheRunAnUpdateOwedAndOneTheLimitStoppedDoesNot(): void
    {
        $pages = ['tmdb 0' => ['last' => 40, 'series' => 2, 'fetched' => [20, 40], 'requests' => 6, 'stopped' => false, 'failure' => null]];

        self::assertTrue($this->runTask($pages, ['tmdb' => 2])->isSuccess());
        self::assertSame(['0'], $this->owedWrites, 'The run reached its end.');

        $this->owedWrites = [];
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginSystemRun(60);
        $clock->advance(61);
        $stopped = $this->runTask($pages, ['tmdb' => 2], deadline: $deadline);
        self::assertTrue($stopped->isSuccess(), $stopped->getMessage());
        $outcome = $stopped->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('canceled', $outcome->terminalStatus(), 'The time limit stopped the run, which goes on from its place.');
        self::assertSame(NameMark::fromStars('*Fetch Other Orders* stopped at its time limit of 1 minute, and the next run goes on from there.'), $outcome->terminalMessage());
        self::assertSame([], $this->owedWrites, 'The run stays owed, so the next one fetches the rest.');
    }

    /**
     * m498b item 1, the decision on 496's row 1, "Yes, ask again": the run an update owes
     * settles only once every series has had an answer. A series TMDB or TVDB did not answer for
     * keeps the run owed and is asked again by itself after a wait, the run says how many series
     * wait for which provider, and it is Completed with errors, because its work was not all done.
     * A run nobody owes says that a later run asks again.
     */
    public function testASeriesThatHadNoAnswerKeepsTheRunOwedAndIsAskedAgainAfterAWait(): void
    {
        $pages = ['tmdb 0' => ['last' => 40, 'series' => 2, 'fetched' => [20], 'requests' => 6, 'stopped' => false, 'failure' => null]];
        $this->awaiting = ['tmdb' => 2, 'tvdb' => 1];
        $ran = $this->runTask($pages, ['tmdb' => 2]);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertNotContains('0', $this->owedWrites, 'The run stays owed.');
        self::assertCount(1, $this->owedWrites, 'It is asked again after a wait.');
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $this->owedWrites[0]);
        $outcome = $ran->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            ['completed_with_errors', 'Tabularr asked TMDB for the episode orders in 6 requests. TMDB still owes 2 more and TVDB still owes 1 more, so Tabularr asks for their episode orders again by itself after a wait. 1 series fetched.'],
            [$outcome->terminalStatus(), $outcome->terminalMessage()],
        );

        $this->owedWrites = [];
        $this->owed = false;
        $this->awaiting = ['tvdb' => 1];
        $later = $this->runTask($pages, ['tmdb' => 2])->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $later);
        self::assertStringEndsWith(NameMark::fromStars('TVDB still owes 1 more, so a later run of *Fetch Other Orders* asks for its episode orders again. 1 series fetched.'), $later->terminalMessage());
        self::assertSame(['0'], $this->owedWrites, 'A run nobody owes owes nothing after it either.');
    }

    public function testARunWithNothingMissingSaysSo(): void
    {
        $ran = $this->runTask(['tmdb 0' => ['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false, 'failure' => null], 'tvdb 0' => ['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false, 'failure' => null]], []);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame('Every series holds the episode orders its metadata providers offer, so nothing was fetched. No changes needed.', $ran->getMessage());
    }

    public function testAProviderThatEndsTheRunLeavesTheRestForTheNextOne(): void
    {
        $ran = $this->runTask([
            'tmdb 0' => ['last' => 40, 'series' => 2, 'fetched' => [40], 'requests' => 6, 'stopped' => true, 'failure' => null],
            'tvdb 0' => ['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false, 'failure' => null],
        ], ['tmdb' => 9]);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['tmdb 0', 'tvdb 0'], $this->asked, 'TMDB is not asked again after it ended the run, and TVDB still is.');
        self::assertSame('Tabularr asked TMDB for the episode orders in 6 requests. TMDB ended the run before Tabularr had asked about them all, so the next run asks for the rest. 1 series fetched.', $ran->getMessage());
    }

    /**
     * Two providers that do not answer leave the run Completed with errors, and its message names
     * both together first, with why, once, and then what the run did.
     */
    public function testTwoProvidersThatDoNotAnswerAreNamedFirstTogether(): void
    {
        $ran = $this->runTask([
            'tmdb 0' => ['last' => 40, 'series' => 2, 'fetched' => [], 'requests' => 2, 'stopped' => true, 'failure' => ConnectionFailure::Refused],
            'tvdb 0' => ['last' => 70, 'series' => 3, 'fetched' => [], 'requests' => 2, 'stopped' => true, 'failure' => ConnectionFailure::Refused],
        ], ['tmdb' => 2, 'tvdb' => 3]);

        self::assertTrue($ran->isSuccess());
        $outcome = $ran->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            [
                'completed_with_errors',
                'TMDB and TVDB did not answer, so the next run asks them again. '
                . 'Nothing is accepting connections at api.themoviedb.org or api4.thetvdb.com.',
            ],
            [$outcome->terminalStatus(), $outcome->terminalMessage()],
        );
    }

    /**
     * A provider that did not answer the run an update owed is named once, with what Tabularr does
     * about it, which is to ask its series again by itself after a wait, and the sentence that
     * counts the series still waiting then gives only the count. A run nobody owes says that the
     * next run fetches them, once too.
     */
    public function testAProviderThatDidNotAnswerTheOwedRunIsNamedOnceWithWhatTabularrDoesAboutIt(): void
    {
        $pages = [
            'tmdb 0'  => ['last' => 40, 'series' => 2, 'fetched' => [], 'requests' => 2, 'stopped' => true, 'failure' => ConnectionFailure::Refused],
            'tvdb 0'  => ['last' => 70, 'series' => 3, 'fetched' => [40, 50, 70], 'requests' => 9, 'stopped' => false, 'failure' => null],
            'tvdb 70' => ['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false, 'failure' => null],
        ];
        $this->awaiting = ['tmdb' => 2];

        $outcome = $this->runTask($pages, ['tmdb' => 2, 'tvdb' => 3])->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            'TMDB did not answer, so Tabularr asks for the orders it offers again by itself after a wait. '
            . 'Nothing is accepting connections at api.themoviedb.org. '
            . 'Tabularr asked TVDB for the episode orders in 11 requests. '
            . 'TMDB still owes 2 more. 3 series fetched.',
            $outcome->terminalMessage(),
        );

        // A run that fetched nothing has no sentence between the two, and leaves no gap for one.
        $outcome = $this->runTask(['tmdb 0' => $pages['tmdb 0']], ['tmdb' => 2, 'tvdb' => 0])->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            'TMDB did not answer, so Tabularr asks for the orders it offers again by itself after a wait. '
            . 'Nothing is accepting connections at api.themoviedb.org. '
            . 'TMDB still owes 2 more.',
            $outcome->terminalMessage(),
        );

        $this->owed = false;
        $outcome = $this->runTask($pages, ['tmdb' => 2, 'tvdb' => 3])->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            'TMDB did not answer, so the next run asks it again. '
            . 'Nothing is accepting connections at api.themoviedb.org. '
            . 'Tabularr asked TVDB for the episode orders in 11 requests. '
            . 'TMDB still owes 2 more. 3 series fetched.',
            $outcome->terminalMessage(),
        );
    }

    /** A provider the connection monitor holds unavailable is not asked, and the message says since when and why. */
    public function testAProviderTheMonitorHoldsUnavailableIsLeftOut(): void
    {
        $reach = ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class), [
            'tmdb' => new ConnectionOutage('2026-12-09 15:14:00', 'TMDB did not answer at api.themoviedb.org; the name api.themoviedb.org could not be found.'),
        ]);
        $ran = $this->runTask([
            'tvdb 0'  => ['last' => 70, 'series' => 1, 'fetched' => [70], 'requests' => 3, 'stopped' => false, 'failure' => null],
            'tvdb 70' => ['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false, 'failure' => null],
        ], ['tmdb' => 4, 'tvdb' => 1], $reach);

        self::assertTrue($ran->isSuccess());
        $outcome = $ran->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(['tvdb 0', 'tvdb 70'], $this->asked, 'TMDB is not asked.');
        self::assertSame(
            [
                'completed_with_errors',
                UnbrokenTimes::in('TMDB was left out, so the next run asks it again, because it has been unavailable since 2026-12-09 15:14:00. ')
                . 'TMDB did not answer at api.themoviedb.org; the name api.themoviedb.org could not be found. '
                . 'Tabularr asked TVDB for the episode orders in 3 requests. 1 series fetched.',
            ],
            [$outcome->terminalStatus(), $outcome->terminalMessage()],
        );
    }

    /**
     * A provider that answered none of a small library's few requests is named first too, though
     * its requests were too few to end the run, and the next page is not asked of it.
     */
    public function testAProviderThatAnsweredNothingOnAPageIsNamedThoughTheRunWentOn(): void
    {
        $ran = $this->runTask([
            'tmdb 0' => ['last' => 40, 'series' => 2, 'fetched' => [], 'requests' => 2, 'stopped' => false, 'failure' => ConnectionFailure::Refused],
            'tvdb 0' => ['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false, 'failure' => null],
        ], ['tmdb' => 2, 'tvdb' => 0]);

        self::assertTrue($ran->isSuccess());
        $outcome = $ran->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(['tmdb 0', 'tvdb 0'], $this->asked, 'TMDB is not asked for the page after 40.');
        self::assertSame('completed_with_errors', $outcome->terminalStatus());
        self::assertStringStartsWith(
            'TMDB did not answer, so the next run asks it again. Nothing is accepting connections at api.themoviedb.org.',
            $outcome->terminalMessage(),
        );
    }

    /**
     * @param array<string, array{last: int, series: int, fetched: list<int>, requests: int, stopped: bool, failure: ConnectionFailure|null}> $pages
     * @param array<string, int> $missing
     * @return Result<mixed>
     */
    private function runTask(array $pages, array $missing, ?ConnectionReach $reach = null, ?TaskDeadline $deadline = null): Result
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('upsertRaw')->willReturnCallback(function (string $key, string $value): Result {
            $this->owedWrites[] = $value;

            return Result::successWithBool(true);
        });
        $settings->method('getByKey')->willReturnCallback(fn(string $key): Result => Result::successWithArray(['value' => $key === FetchOtherOrdersOwed::KEY && $this->owed ? '1' : '']));
        $fetch = self::createStub(EpisodeOrderFetch::class);
        $fetch->method('available')->willReturn(true);
        $fetch->method('availableFor')->willReturn(true);
        $fetch->method('connectionFor')->willReturnCallback(static fn(ExternalIdScheme $scheme): Connection => $scheme === ExternalIdScheme::Tmdb
            ? new Connection('tmdb', 'TMDB', 'tmdb', true, 'api.themoviedb.org', 0, true, '', 'key', '')
            : new Connection('tvdb', 'TVDB', 'tvdb', true, 'api4.thetvdb.com', 0, true, '', 'key', ''));
        $fetch->method('countMissing')->willReturnCallback(static fn(ExternalIdScheme $scheme): int => $missing[$scheme->value] ?? 0);
        $fetch->method('countAwaiting')->willReturnCallback(fn(ExternalIdScheme $scheme): int => $this->awaiting[$scheme->value] ?? 0);
        $fetch->method('fetchMissingPage')->willReturnCallback(function (ExternalIdScheme $scheme, int $after) use ($pages): Result {
            $key = $scheme->value . ' ' . $after;
            $this->asked[] = $key;

            return Result::successWithArray($pages[$key] ?? ['last' => 0, 'series' => 0, 'fetched' => [], 'requests' => 0, 'stopped' => false, 'failure' => null]);
        });
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent, string $message): void {
            $this->lines[] = $message;
        });
        $task = new FetchOtherOrdersSystemTask(
            $fetch,
            $deadline ?? new TaskDeadline(new SettableMonotonicClock()),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $reach ?? ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class)),
            new FetchOtherOrdersOwed($settings),
        );

        $checked = $task->execute(new TaskExecutionContext(9, TaskKeys::of(FetchOtherOrdersSystemTask::class), [], [], null), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($checked);

        return $checked;
    }
}
