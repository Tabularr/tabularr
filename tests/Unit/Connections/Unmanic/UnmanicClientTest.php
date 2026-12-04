<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Unmanic;

use App\Connections\Unmanic\UnmanicClient;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/**
 * Unmanic's in-progress read resolves the workers' task ids to full paths, and the queue read
 * pages the pending list, from the shapes measured on Unmanic 0.4.1.
 */
final class UnmanicClientTest extends TestCase
{
    private const string BASE = 'http://unmanic.invalid:8888';

    private const string WORKERS = '{"workers_status": [{"id": "Default-0", "idle": false, "current_task": 2, "current_file": "B.mkv"}, {"id": "Default-1", "idle": true, "current_task": null, "current_file": ""}]}';

    private const string IDLE = '{"workers_status": [{"id": "Default-0", "idle": true, "current_task": null, "current_file": ""}]}';

    public function testTheWorkersTaskIdsResolveToTheirFullPaths(): void
    {
        $fixture = $this->fixture([
            Fixture::response(self::WORKERS),
            Fixture::response('{"results": [{"id": 2, "abspath": "/library/tv/B.mkv", "status": "in_progress"}]}'),
        ]);

        self::assertSame(['/library/tv/B.mkv'], $this->client($fixture)->inProgressPaths(self::BASE));
        self::assertSame(
            [['GET', self::BASE . '/unmanic/api/v2/workers/status', null], ['POST', self::BASE . '/unmanic/api/v2/pending/status/get', ['id_list' => [2]]]],
            array_map(static fn(array $request): array => [$request[1], $request[2], $request[4] ?? null], $fixture->requests),
        );
    }

    /** Measured on Unmanic 0.4.1: a finished task is `processed` and on no worker while its output is copied back. */
    public function testATaskBeingCopiedBackStaysInProgress(): void
    {
        $fixture = $this->fixture([
            Fixture::response(self::WORKERS),
            Fixture::response('{"results": [{"id": 2, "abspath": "/library/tv/B.mkv", "status": "in_progress"}]}'),
            Fixture::response(self::IDLE),
            Fixture::response('{"results": [{"id": 2, "abspath": "/library/tv/B.mkv", "status": "processed"}]}'),
        ]);
        $client = $this->client($fixture);

        $client->inProgressPaths(self::BASE);

        self::assertSame(['/library/tv/B.mkv'], $client->inProgressPaths(self::BASE));
        self::assertSame(['id_list' => [2]], $fixture->requests[3][4] ?? null);
    }

    /** Unmanic answers 500 when none of the ids it is asked about exists. */
    public function testAFinishedTaskDropsOutOnceUnmanicForgetsIt(): void
    {
        $fixture = $this->fixture([
            Fixture::response(self::WORKERS),
            Fixture::response('{"results": [{"id": 2, "abspath": "/library/tv/B.mkv", "status": "in_progress"}]}'),
            Fixture::response(self::IDLE),
            Fixture::response('{"error": "500: Failed to fetch pending tasks status"}', 500),
            Fixture::response(self::IDLE),
        ]);
        $client = $this->client($fixture);
        $client->inProgressPaths(self::BASE);

        self::assertSame([], $client->inProgressPaths(self::BASE));
        self::assertSame([], $client->inProgressPaths(self::BASE), 'The forgotten id is not asked about again.');
        self::assertCount(5, $fixture->requests);
    }

    public function testAForgottenIdBesideARunningTaskIsAskedAboutAgainWithoutIt(): void
    {
        $fixture = $this->fixture([
            Fixture::response(self::WORKERS),
            Fixture::response('{"results": [{"id": 2, "abspath": "/library/tv/B.mkv", "status": "in_progress"}]}'),
            Fixture::response('{"workers_status": [{"id": "Default-0", "idle": false, "current_task": 3}]}'),
            Fixture::response('{"error": "500: Failed to fetch pending tasks status"}', 500),
            Fixture::response('{"results": [{"id": 3, "abspath": "/library/tv/C.mkv", "status": "in_progress"}]}'),
        ]);
        $client = $this->client($fixture);
        $client->inProgressPaths(self::BASE);

        self::assertSame(['/library/tv/C.mkv'], $client->inProgressPaths(self::BASE));
        self::assertSame([['id_list' => [3, 2]], ['id_list' => [3]]], [$fixture->requests[3][4] ?? null, $fixture->requests[4][4] ?? null]);
    }

    /** Task ids restart at 1 once the pending table empties, so a remembered id can name a waiting task. */
    public function testAReusedIdThatOnlyWaitsIsNotInProgress(): void
    {
        $fixture = $this->fixture([
            Fixture::response(self::WORKERS),
            Fixture::response('{"results": [{"id": 2, "abspath": "/library/tv/B.mkv", "status": "in_progress"}]}'),
            Fixture::response(self::IDLE),
            Fixture::response('{"results": [{"id": 2, "abspath": "/library/tv/Other.mkv", "status": "pending"}]}'),
        ]);
        $client = $this->client($fixture);
        $client->inProgressPaths(self::BASE);

        self::assertSame([], $client->inProgressPaths(self::BASE));
    }

    public function testIdleWorkersMeanNothingInProgressWithoutASecondRequest(): void
    {
        $fixture = $this->fixture([Fixture::response('{"workers_status": [{"id": "Default-0", "idle": true, "current_task": null}]}')]);

        self::assertSame([], $this->client($fixture)->inProgressPaths(self::BASE));
        self::assertCount(1, $fixture->requests);
    }

    /** @return iterable<string, array{list<array<string, mixed>>}> */
    public static function failedInProgressReads(): iterable
    {
        yield 'workers unreachable' => [[Fixture::response('', 0, 'Connection refused')]];
        yield 'workers not a list' => [[Fixture::response('{"error": "nope"}')]];
        yield 'status read refused' => [[Fixture::response(self::WORKERS), Fixture::response('{}', 500)]];
        yield 'status read malformed' => [[Fixture::response(self::WORKERS), Fixture::response('{broken')]];
    }

    /** @param list<array<string, mixed>> $responses */
    #[DataProvider('failedInProgressReads')]
    public function testAFailedInProgressReadIsNull(array $responses): void
    {
        self::assertNull($this->client($this->fixture($responses))->inProgressPaths(self::BASE));
    }

    public function testTheQueueIsReadPageByPageUntilAShortPage(): void
    {
        $full = json_encode(['results' => array_map(static fn(int $i): array => ['id' => $i, 'abspath' => '/library/' . $i . '.mkv'], range(1, 500))]);
        self::assertIsString($full);
        $fixture = $this->fixture([
            Fixture::response($full),
            Fixture::response('{"recordsTotal": 501, "results": [{"id": 501, "abspath": "/library/501.mkv"}, {"id": 502}]}'),
        ]);

        $paths = $this->client($fixture)->queuedPaths(self::BASE);

        self::assertIsArray($paths);
        self::assertCount(501, $paths);
        self::assertSame('/library/501.mkv', $paths[500]);
        self::assertSame([['start' => 0, 'length' => 500], ['start' => 500, 'length' => 500]], array_column($fixture->requests, 4));
    }

    public function testATruncatedQueueIsNull(): void
    {
        $full = json_encode(['results' => array_map(static fn(int $i): array => ['id' => $i, 'abspath' => '/library/' . $i . '.mkv'], range(1, 500))]);
        self::assertIsString($full);
        $fixture = $this->fixture([Fixture::response($full)]);

        self::assertNull($this->client($fixture)->queuedPaths(self::BASE));
        self::assertCount(200, $fixture->requests);
    }

    public function testAMalformedQueuePageIsNull(): void
    {
        self::assertNull($this->client($this->fixture([Fixture::response('{"results": {"1": "x"}}')]))->queuedPaths(self::BASE));
    }

    /** @param list<array<string, mixed>> $responses */
    private function fixture(array $responses): Fixture
    {
        /** @var list<array{ok: bool, status: int, body: string, error: string|null, errno: int, content_type: string}> $responses */
        return new Fixture(self::createStub(HttpClient::class), $responses);
    }

    private function client(Fixture $fixture): UnmanicClient
    {
        return new UnmanicClient($fixture->http, $fixture->logger);
    }
}
