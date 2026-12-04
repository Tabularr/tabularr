<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\ServarrCommandClient;
use App\Connections\Servarr\Clients\ServarrCommandWaiter;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Models\ServarrCommand;
use App\Connections\Servarr\Models\ServarrCommandStatus;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Models\LogLevel;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Drives the waiter against a scripted `GET /command/{id}` and a fake clock that advances
 * by each requested sleep, so the interval growth and the deadline are observed without
 * spending time.
 */
final class ServarrCommandWaiterTest extends TestCase
{
    private float $clock = 0.0;

    /** @var list<int> */
    private array $sleeps = [];

    /** @var list<string> */
    private array $requestedUrls = [];

    /**
     * @param list<array{ok: bool, status: int, body: string}|null> $responses A null repeats the last response forever.
     */
    private function waiter(array $responses, ?SpyLogger $logger = null): ServarrCommandWaiter
    {
        $logger ??= new SpyLogger();
        $http = self::createStub(HttpClient::class);
        $last = null;
        $http->method('get')->willReturnCallback(function (string $url) use (&$responses, &$last): array {
            $this->requestedUrls[] = $url;
            $next = array_shift($responses) ?? $last;
            $last = $next;
            return ['ok' => $next['ok'] ?? true, 'status' => $next['status'] ?? 200, 'body' => $next['body'] ?? '', 'error' => null, 'content_type' => 'application/json'];
        });

        return new ServarrCommandWaiter(
            $logger,
            new ResultHandler($logger),
            new ServarrCommandClient($logger, $http, new ServarrFetchFailureTracker()),
            fn(): float => $this->clock,
            function (int $seconds): void {
                $this->sleeps[] = $seconds;
                $this->clock += $seconds;
            },
        );
    }

    /** @return array{ok: bool, status: int, body: string} */
    private static function answer(string $status): array
    {
        return ['ok' => true, 'status' => 200, 'body' => json_encode(['id' => 7, 'name' => 'RescanSeries', 'status' => $status], JSON_THROW_ON_ERROR)];
    }

    private static function context(): ServarrContext
    {
        /** @phpstan-ignore argument.type */
        return new ServarrContext(ServarrTypeMeta::forType('sonarr'), '/titles/Show', 'http://host', 'api-key');
    }

    private static function queued(): ServarrCommand
    {
        return new ServarrCommand(7, 'RescanSeries', ServarrCommandStatus::Queued);
    }

    public function testACommandThatCompletesReturnsCompletedAfterGrowingIntervals(): void
    {
        $waiter = $this->waiter([self::answer('queued'), self::answer('started'), self::answer('started'), self::answer('completed')]);

        $result = $waiter->wait(self::context(), self::queued());

        self::assertTrue($result->isSuccess());
        self::assertSame(ServarrCommandStatus::Completed, $result->getValue());
        self::assertSame([1, 2, 4, 8], $this->sleeps);
        self::assertSame(array_fill(0, 4, 'http://host/api/v3/command/7'), $this->requestedUrls);
    }

    public function testACommandAlreadyCompletedIsNotReadAgain(): void
    {
        $waiter = $this->waiter([]);

        $result = $waiter->wait(self::context(), new ServarrCommand(7, 'RescanSeries', ServarrCommandStatus::Completed));

        self::assertTrue($result->isSuccess());
        self::assertSame([], $this->requestedUrls);
    }

    public function testTheIntervalStopsGrowingAtTenSeconds(): void
    {
        $waiter = $this->waiter(array_merge(array_fill(0, 6, self::answer('started')), [self::answer('completed')]));

        self::assertTrue($waiter->wait(self::context(), self::queued())->isSuccess());

        self::assertSame([1, 2, 4, 8, 10, 10, 10], $this->sleeps);
    }

    /** @return iterable<string, array{string}> */
    public static function unsuccessfulEnds(): iterable
    {
        foreach ([ServarrCommandStatus::Failed, ServarrCommandStatus::Aborted, ServarrCommandStatus::Canceled, ServarrCommandStatus::Orphaned] as $status) {
            yield $status->value => [$status->value];
        }
    }

    #[DataProvider('unsuccessfulEnds')]
    public function testEveryEndOtherThanCompletedIsACommandFailure(string $status): void
    {
        $waiter = $this->waiter([self::answer($status)]);

        $result = $waiter->wait(self::context(), self::queued());

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('ended as ' . $status, $result->getMessage());
        // A caller tells a command that ran from one that was never taken by this reason.
        self::assertSame(\App\MediaManager\MediaManagerCommandFailureReason::RanUnsuccessfully, $result->getFailureReason());
        self::assertSame(LogLevel::Error, $result->getLogLevel());
    }

    public function testACompletedCommandWithAnUnsuccessfulResultIsAFailure(): void
    {
        $body = json_encode(['id' => 7, 'name' => 'RescanSeries', 'status' => 'completed', 'result' => 'unsuccessful'], JSON_THROW_ON_ERROR);
        $waiter = $this->waiter([['ok' => true, 'status' => 200, 'body' => $body]]);

        $result = $waiter->wait(self::context(), self::queued());

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('ended as completed with an unsuccessful result', $result->getMessage());
    }

    public function testACompletedCommandWithASuccessfulResultSucceeds(): void
    {
        $body = json_encode(['id' => 7, 'name' => 'RescanSeries', 'status' => 'completed', 'result' => 'successful'], JSON_THROW_ON_ERROR);
        $waiter = $this->waiter([['ok' => true, 'status' => 200, 'body' => $body]]);

        self::assertTrue($waiter->wait(self::context(), self::queued())->isSuccess());
    }

    public function testACommandStillRunningAtTheDeadlineIsAWarning(): void
    {
        $waiter = $this->waiter([self::answer('started'), null]);

        $result = $waiter->wait(self::context(), self::queued());

        self::assertTrue($result->isRuntimeFailure());
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
        self::assertStringContainsString('still started after ' . SettingsRegistry::SERVARR_COMMAND_WAIT_SECONDS . ' seconds', $result->getMessage());
        self::assertSame((float) SettingsRegistry::SERVARR_COMMAND_WAIT_SECONDS, $this->clock);
    }

    /** A read that is retried is a notice, so a dropped request adds no Events row. */
    public function testOneFailedReadIsRetried(): void
    {
        $logger = new SpyLogger();
        $waiter = $this->waiter([['ok' => false, 'status' => 503, 'body' => ''], self::answer('completed')], $logger);

        $result = $waiter->wait(self::context(), self::queued());

        self::assertTrue($result->isSuccess());
        self::assertCount(2, $this->requestedUrls);
        self::assertStringContainsString('Could not read command 7', implode("\n", $logger->messagesAt(LogLevel::Notice)));
        self::assertStringNotContainsString('Could not read command 7', implode("\n", $logger->messagesAt(LogLevel::Error)));
    }

    /** A server that stops answering may still finish the command, so the end is a warning like the deadline. */
    public function testThreeFailedReadsInARowEndTheWaitWithAWarning(): void
    {
        $waiter = $this->waiter([['ok' => false, 'status' => 503, 'body' => ''], null]);

        $result = $waiter->wait(self::context(), self::queued());

        self::assertTrue($result->isRuntimeFailure());
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
        self::assertStringContainsString('after 3 failed status reads', $result->getMessage());
        self::assertCount(3, $this->requestedUrls);
    }

    public function testAMalformedStatusCountsAsAFailedRead(): void
    {
        $waiter = $this->waiter([['ok' => true, 'status' => 200, 'body' => '{"id":7,"status":"paused"}'], null]);

        $result = $waiter->wait(self::context(), self::queued());

        self::assertTrue($result->isFailure());
        self::assertCount(3, $this->requestedUrls);
    }

    public function testSuccessfulReadResetsTheConsecutiveFailureCount(): void
    {
        $failure = ['ok' => false, 'status' => 503, 'body' => ''];
        $waiter = $this->waiter([$failure, $failure, self::answer('started'), $failure, $failure, $failure]);

        $result = $waiter->wait(self::context(), self::queued());

        self::assertTrue($result->isRuntimeFailure());
        self::assertCount(6, $this->requestedUrls);
        self::assertStringContainsString('after 3 failed status reads', $result->getMessage());
    }

    public function testFractionalRemainingBudgetRoundsTheLastSleepUp(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(self::answer('started'));
        $logger = new SpyLogger();
        $reads = 0;
        $waiter = new ServarrCommandWaiter(
            $logger,
            new ResultHandler($logger),
            new ServarrCommandClient($logger, $http, new ServarrFetchFailureTracker()),
            function () use (&$reads): float {
                return $this->clock + ($reads++ === 0 ? 0 : 0.25);
            },
            function (int $seconds): void {
                $this->sleeps[] = $seconds;
                $this->clock += $seconds;
            },
        );

        self::assertTrue($waiter->wait(self::context(), self::queued())->isRuntimeFailure());
        self::assertSame((float) SettingsRegistry::SERVARR_COMMAND_WAIT_SECONDS, $this->clock);
        self::assertSame(5, end($this->sleeps));
    }
    /** Edit title waits on a web request, so it passes a budget of seconds rather than minutes. */
    public function testACallersBudgetReplacesTheTaskWorkersBudget(): void
    {
        $waiter = $this->waiter([self::answer('started'), null]);

        $result = $waiter->wait(self::context(), self::queued(), 20);

        self::assertTrue($result->isRuntimeFailure());
        self::assertStringContainsString('still started after 20 seconds', $result->getMessage());
        self::assertSame(20.0, $this->clock);
    }
}
