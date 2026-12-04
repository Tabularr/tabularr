<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\FileFlows;

use App\Connections\FileFlows\FileFlowsClient;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/**
 * FileFlows' in-progress read takes each runner's path from the status, and the queue read
 * pages every waiting status, from the shapes measured on FileFlows 26.10.9.
 */
final class FileFlowsClientTest extends TestCase
{
    private const string BASE = 'http://fileflows.invalid:19200';

    private const string TOKEN = 'lab-token';

    private const string STATUS = '{"queue": 2, "processing": 1, "processed": 0, "time": "0:25", "processingFiles": [{"name": "/media/tv/B.mkv", "relativePath": "", "library": "Manually Added", "step": "FFmpeg Builder: Executor", "stepPercent": 1.78}]}';

    public function testTheRunnersFilesComeFromTheStatus(): void
    {
        $fixture = $this->fixture([Fixture::response(self::STATUS)]);

        self::assertSame(['/media/tv/B.mkv'], $this->client($fixture)->inProgressPaths(self::BASE, self::TOKEN));
        self::assertSame([['GET', self::BASE . '/api/status']], array_map(static fn(array $request): array => [$request[1], $request[2]], $fixture->requests));
    }

    public function testEveryRequestIsSignedWithTheToken(): void
    {
        $fixture = $this->fixture([Fixture::response(self::STATUS)]);
        $this->client($fixture)->inProgressPaths(self::BASE, self::TOKEN);

        $headers = self::headers($fixture->requests[0]);
        self::assertSame(
            hash_hmac('sha256', 'GET:/api/status:' . $headers['X-Timestamp'] . ':' . $headers['X-Nonce'] . ':', self::TOKEN),
            $headers['X-Signature'],
        );
        self::assertStringNotContainsString(self::TOKEN, implode("\n", $headers));
    }

    public function testNoRunnerMeansNothingInProgress(): void
    {
        self::assertSame([], $this->client($this->fixture([Fixture::response('{"queue": 0, "processing": 0, "processingFiles": []}')]))->inProgressPaths(self::BASE, self::TOKEN));
    }

    /** @return iterable<string, array{list<array<string, mixed>>}> */
    public static function failedReads(): iterable
    {
        yield 'unreachable' => [[Fixture::response('', 0, 'Connection refused')]];
        yield 'API off or unlicensed' => [[Fixture::response('', 404)]];
        yield 'refused signature' => [[Fixture::response('Unauthorized: Invalid signature', 401)]];
        yield 'no file list' => [[Fixture::response('{"queue": 0}')]];
        yield 'malformed' => [[Fixture::response('{broken')]];
    }

    /** @param list<array<string, mixed>> $responses */
    #[DataProvider('failedReads')]
    public function testAFailedInProgressReadIsNull(array $responses): void
    {
        self::assertNull($this->client($this->fixture($responses))->inProgressPaths(self::BASE, self::TOKEN));
    }

    public function testTheQueueReadsUnprocessedOutOfScheduleAndOnHoldFiles(): void
    {
        $fixture = $this->fixture([
            Fixture::response('[{"Uid": "c9c3", "Name": "/media/tv/C.mkv", "Status": 0}, {"Uid": "97fc", "Name": "/media/tv/D.mkv", "Status": 0}]'),
            Fixture::response('[]'),
            Fixture::response('[{"Uid": "e1", "Name": "/media/tv/E.mkv", "Status": -3}]'),
        ]);

        self::assertSame(['/media/tv/C.mkv', '/media/tv/D.mkv', '/media/tv/E.mkv'], $this->client($fixture)->queuedPaths(self::BASE, self::TOKEN));
        self::assertSame(
            [
                self::BASE . '/api/library-file?status=0&skip=0&top=250',
                self::BASE . '/api/library-file?status=-1&skip=0&top=250',
                self::BASE . '/api/library-file?status=-3&skip=0&top=250',
            ],
            array_column($fixture->requests, 2),
        );
    }

    public function testTheQueueIsReadPageByPageUntilAShortPage(): void
    {
        $fixture = $this->fixture([
            Fixture::response(self::page(1, 250)),
            Fixture::response('[{"Name": "/media/251.mkv"}, {"Name": ""}]'),
            Fixture::response('[]'),
        ]);

        $paths = $this->client($fixture)->queuedPaths(self::BASE, self::TOKEN);

        self::assertIsArray($paths);
        self::assertCount(251, $paths);
        self::assertSame('/media/251.mkv', $paths[250]);
        self::assertSame(self::BASE . '/api/library-file?status=0&skip=250&top=250', $fixture->requests[1][2]);
    }

    public function testATruncatedQueueIsNull(): void
    {
        $fixture = $this->fixture([Fixture::response(self::page(1, 250))]);

        self::assertNull($this->client($fixture)->queuedPaths(self::BASE, self::TOKEN));
        self::assertCount(200, $fixture->requests);
        self::assertSame(['FileFlowsClient: the files with status 0 exceeded 200 pages, so the queue counts as unread.'], $fixture->diagnostics());
    }

    public function testAFailedStatusFailsTheWholeQueue(): void
    {
        $fixture = $this->fixture([Fixture::response('[{"Name": "/media/C.mkv"}]'), Fixture::response('', 0, 'Operation timed out')]);

        self::assertNull($this->client($fixture)->queuedPaths(self::BASE, self::TOKEN));
    }

    public function testAQueuePageThatIsNotAListIsNull(): void
    {
        self::assertNull($this->client($this->fixture([Fixture::response('{"Name": "/media/C.mkv"}')]))->queuedPaths(self::BASE, self::TOKEN));
    }

    private static function page(int $from, int $to): string
    {
        $json = json_encode(array_map(static fn(int $i): array => ['Name' => '/media/' . $i . '.mkv', 'Status' => 0], range($from, $to)));
        self::assertIsString($json);

        return $json;
    }

    /**
     * @param array<mixed> $request
     * @return array<string, string>
     */
    private static function headers(array $request): array
    {
        $headers = [];
        self::assertIsArray($request[3]);
        foreach ($request[3] as $line) {
            self::assertIsString($line);
            [$name, $value] = explode(': ', $line, 2);
            $headers[$name] = $value;
        }

        return $headers;
    }

    /** @param list<array<string, mixed>> $responses */
    private function fixture(array $responses): Fixture
    {
        /** @var list<array{ok: bool, status: int, body: string, error: string|null, errno: int, content_type: string}> $responses */
        return new Fixture(self::createStub(HttpClient::class), $responses);
    }

    private function client(Fixture $fixture): FileFlowsClient
    {
        return new FileFlowsClient($fixture->http, $fixture->logger);
    }
}
