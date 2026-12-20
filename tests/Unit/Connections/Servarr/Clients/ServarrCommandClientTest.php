<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrCommandClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Models\ServarrCommand;
use App\Connections\Servarr\Models\ServarrCommandStatus;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Drives `POST /command` and `GET /command/{id}` over a stubbed HttpClient, observing the
 * URL, the payload and the command read back from each answer.
 */
final class ServarrCommandClientTest extends TestCase
{
    /** @var array{url: string, body: array<array-key, mixed>} */
    private array $posted = ['url' => '', 'body' => []];

    private SpyLogger $logger;

    private function client(int $status, string $body, ?string $error = null): ServarrCommandClient
    {
        $response = ['ok' => $status > 0 && $status < 400, 'status' => $status, 'body' => $body, 'error' => $error, 'content_type' => 'application/json'];
        $http = self::createStub(HttpClient::class);
        $http->method('post')->willReturnCallback(function (string $url, array $headers, array $jsonBody) use ($response): array {
            $this->posted = ['url' => $url, 'body' => $jsonBody];
            return $response;
        });
        $http->method('get')->willReturn($response);

        $this->logger = new SpyLogger();

        return new ServarrCommandClient($this->logger, $http, new ServarrFetchFailureTracker());
    }

    private static function context(string $type = 'sonarr'): ServarrContext
    {
        /** @phpstan-ignore argument.type */
        return new ServarrContext(ServarrTypeMeta::forType($type), '/titles/Show', 'http://host', 'api-key');
    }

    public function testSendPostsThePayloadAndReturnsTheQueuedCommand(): void
    {
        $client = $this->client(201, '{"id":41,"name":"RescanSeries","status":"queued","body":{"seriesId":77}}');

        $result = $client->send(self::context(), ['name' => 'RescanSeries', 'seriesId' => 77]);

        self::assertTrue($result->isSuccess());
        self::assertEquals(new ServarrCommand(41, 'RescanSeries', ServarrCommandStatus::Queued), $result->getValue());
        self::assertSame('http://host/api/v3/command', $this->posted['url']);
        self::assertSame(['name' => 'RescanSeries', 'seriesId' => 77], $this->posted['body']);
    }

    public function testADuplicateOfAQueuedCommandReturnsThatCommandsIdAndStatus(): void
    {
        $client = $this->client(201, '{"id":12,"name":"RescanSeries","status":"started"}');

        $result = $client->send(self::context(), ['name' => 'RescanSeries', 'seriesId' => 77]);

        self::assertTrue($result->isSuccess());
        self::assertSame(12, $result->getValue()->id);
        self::assertSame(ServarrCommandStatus::Started, $result->getValue()->status);
    }

    public function testARefusedCommandIsACommandFailure(): void
    {
        $client = $this->client(400, '{"message":"Unknown command"}');

        $result = $client->send(self::context(), ['name' => 'Nope']);

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('Unknown command', $result->getMessage());
    }

    public function testAnAnswerWithoutAnIdIsAFailure(): void
    {
        $client = $this->client(201, '{"name":"RescanSeries","status":"queued"}');

        $result = $client->send(self::context(), ['name' => 'RescanSeries']);

        self::assertTrue($result->isUnexpectedValueFailure());
    }

    public function testAnUnknownStatusIsAFailure(): void
    {
        $client = $this->client(200, '{"id":5,"name":"RescanMovie","status":"paused"}');

        $result = $client->get(self::context('radarr'), 5);

        self::assertTrue($result->isUnexpectedValueFailure());
    }

    /**
     * The queue can hold commands for other titles, finished ones, and ones that change no file name.
     * A manual import names the title beside each file.
     */
    public function testAnUnfinishedRenameOfOneTitleIsFoundInTheQueue(): void
    {
        $rename = static fn(string $name, string $status, array $body): array => ['id' => 5, 'name' => $name, 'status' => $status, 'body' => $body];
        foreach ([
            [true, $rename('RenameFiles', 'queued', ['seriesId' => 77])],
            [true, $rename('RenameFiles', 'started', ['seriesId' => 77])],
            [true, $rename('ManualImport', 'queued', ['files' => [['seriesId' => 12], ['seriesId' => 77]]])],
            [false, $rename('RenameFiles', 'completed', ['seriesId' => 77])],
            [false, $rename('RenameFiles', 'queued', ['seriesId' => 12])],
            [false, $rename('RescanSeries', 'queued', ['seriesId' => 77])],
            [false, $rename('ManualImport', 'queued', [])],
        ] as [$left, $command]) {
            $answer = $this->client(200, json_encode([$command], JSON_THROW_ON_ERROR))->hasUnfinishedRename(self::context(), 77);

            self::assertTrue($answer->isSuccess(), $answer->getMessage());
            self::assertSame($left, $answer->getValue(), json_encode($command, JSON_THROW_ON_ERROR));
        }
        self::assertTrue($this->client(503, '')->hasUnfinishedRename(self::context(), 77)->isFailure(), 'A queue that gives no answer may hold one.');
    }

    public function testGetReadsTheCommandById(): void
    {
        $client = $this->client(200, '{"id":5,"name":"RescanMovie","status":"Completed"}');

        $result = $client->get(self::context('radarr'), 5);

        self::assertTrue($result->isSuccess());
        self::assertSame(ServarrCommandStatus::Completed, $result->getValue()->status);
    }

    public function testAFailedGetIsACommandFailure(): void
    {
        $client = $this->client(500, '');

        $result = $client->get(self::context(), 5);

        self::assertTrue($result->isCommandFailure());
    }

    /**
     * A status read that times out logs at notice and nothing at warning or above, because
     * the waiter retries it and its one warning says why the wait ended.
     */
    public function testAStatusReadThatTimesOutLogsBelowWarning(): void
    {
        $client = $this->client(0, '', 'Operation timed out after 120002 milliseconds with 0 bytes received');

        $result = $client->get(self::context(), 561);

        self::assertTrue($result->isCommandFailure());
        self::assertSame(
            [[], [], ['Sonarr did not answer at host. GET http://host/api/v3/command/561: Operation timed out after 120002 milliseconds with 0 bytes received']],
            [$this->logger->messagesAt(LogLevel::Error), $this->logger->messagesAt(LogLevel::Warning), $this->logger->messagesAt(LogLevel::Notice)],
        );
    }

    /** A body that is not a command still logs at error, because that is a defect rather than an outage. */
    public function testAMalformedStatusAnswerStillLogsAtError(): void
    {
        $client = $this->client(200, '"text"');

        $result = $client->get(self::context(), 561);

        self::assertTrue($result->isCommandFailure());
        self::assertCount(1, $this->logger->messagesAt(LogLevel::Error));
    }
    public function testUnfinishedForListsOnlyTheNamedCommandsOfThatItemThatHaveNotFinished(): void
    {
        $client = $this->client(200, (string) json_encode([
            ['id' => 1, 'name' => 'RefreshSeries', 'status' => 'started', 'body' => ['seriesIds' => [3, 5]]],
            ['id' => 2, 'name' => 'RefreshSeries', 'status' => 'completed', 'body' => ['seriesIds' => [5]]],
            ['id' => 3, 'name' => 'RefreshSeries', 'status' => 'queued', 'body' => ['seriesIds' => [9]]],
            ['id' => 4, 'name' => 'RescanSeries', 'status' => 'queued', 'body' => ['seriesId' => 5]],
            ['id' => 5, 'name' => 'RefreshSeries', 'status' => 'queued', 'body' => ['seriesId' => 5]],
            ['id' => 6, 'name' => 'RefreshSeries', 'status' => 'started', 'body' => ['seriesIds' => []]],
        ]));

        $found = $client->unfinishedFor(self::context(), 'RefreshSeries', 5);

        self::assertTrue($found->isSuccess());
        self::assertEquals([
            new ServarrCommand(1, 'RefreshSeries', ServarrCommandStatus::Started),
            new ServarrCommand(5, 'RefreshSeries', ServarrCommandStatus::Queued),
        ], $found->getValue());
    }

    public function testUnfinishedForReadsTheRadarrIdField(): void
    {
        $client = $this->client(200, '[{"id":8,"name":"RefreshMovie","status":"queued","body":{"movieIds":[2]}}]');

        $found = $client->unfinishedFor(self::context('radarr'), 'RefreshMovie', 2);

        self::assertTrue($found->isSuccess());
        self::assertCount(1, $found->getValue());
    }

    /** Only an untargeted pass the scheduler started counts, and every row raises the newest id. */
    public function testScheduledRefreshesKeepsOnlyScheduledWholeLibraryPasses(): void
    {
        $client = $this->client(200, json_encode([
            ['id' => 40, 'name' => 'RefreshSeries', 'status' => 'completed', 'trigger' => 'scheduled', 'body' => []],
            ['id' => 41, 'name' => 'RefreshSeries', 'status' => 'started', 'trigger' => 'manual', 'body' => []],
            ['id' => 42, 'name' => 'RefreshSeries', 'status' => 'queued', 'trigger' => 'scheduled', 'body' => ['seriesIds' => [5]]],
            ['id' => 43, 'name' => 'RefreshSeries', 'status' => 'queued', 'trigger' => 'scheduled', 'body' => ['seriesId' => 5]],
            ['id' => 44, 'name' => 'RssSync', 'status' => 'started', 'trigger' => 'scheduled', 'body' => []],
            ['id' => 45, 'name' => 'RefreshSeries', 'status' => 'started', 'trigger' => 'scheduled', 'body' => ['seriesIds' => []]],
            ['id' => 47, 'name' => 'RescanSeries', 'status' => 'queued', 'trigger' => 'manual', 'body' => ['seriesId' => 5]],
        ], JSON_THROW_ON_ERROR));

        $found = $client->scheduledRefreshes(self::context());

        self::assertTrue($found->isSuccess());
        self::assertSame(47, $found->getValue()->newestCommandId);
        self::assertEquals([
            new ServarrCommand(40, 'RefreshSeries', ServarrCommandStatus::Completed),
            new ServarrCommand(45, 'RefreshSeries', ServarrCommandStatus::Started),
        ], $found->getValue()->passes);
        self::assertEquals([new ServarrCommand(45, 'RefreshSeries', ServarrCommandStatus::Started)], $found->getValue()->unfinished());
        self::assertEquals([new ServarrCommand(45, 'RefreshSeries', ServarrCommandStatus::Started)], $found->getValue()->after(40));
    }

    public function testScheduledRefreshesReadsRadarrsRefreshMovie(): void
    {
        $client = $this->client(200, '[{"id":8,"name":"RefreshMovie","status":"started","trigger":"scheduled","body":{}},{"id":9,"name":"RefreshMovie","status":"queued","trigger":"scheduled","body":{"movieIds":[2]}}]');

        $found = $client->scheduledRefreshes(self::context('radarr'));

        self::assertEquals([new ServarrCommand(8, 'RefreshMovie', ServarrCommandStatus::Started)], $found->getValue()->passes);
    }

    public function testScheduledRefreshesOfAQueueTheAppDoesNotAnswerIsANoticeFailure(): void
    {
        $found = $this->client(503, '')->scheduledRefreshes(self::context());

        self::assertTrue($found->isCommandFailure());
        self::assertSame(LogLevel::Notice, $found->getLogLevel());
    }

    /**
     * Sonarr, Radarr and Lidarr name a move MoveSeries, MoveMovie or MoveArtist, and the editor's
     * BulkMove forms. A finished move and a rename are no move.
     */
    public function testUnfinishedMovesListsTheMoveCommandsThatHaveNotFinished(): void
    {
        $client = $this->client(200, '[{"id":1,"name":"MoveMovie","status":"started"},{"id":2,"name":"BulkMoveSeries","status":"queued"},'
            . '{"id":3,"name":"MoveSeries","status":"completed"},{"id":4,"name":"RenameFiles","status":"started"},{"id":5,"name":"RescanMovie","status":"started"},'
            . '{"id":6,"name":"MoveArtist","status":"started"},"junk"]');

        $found = $client->unfinishedMoves(self::context());

        self::assertTrue($found->isSuccess());
        self::assertSame(['MoveMovie', 'BulkMoveSeries', 'MoveArtist'], $found->getValue());
        self::assertSame([], $this->client(200, '[{"id":3,"name":"MoveSeries","status":"failed"}]')->unfinishedMoves(self::context())->getValue());
    }

    public function testUnfinishedMovesOfAQueueTheAppDoesNotAnswerIsANoticeFailure(): void
    {
        $found = $this->client(503, '')->unfinishedMoves(self::context());

        self::assertTrue($found->isCommandFailure());
        self::assertSame(LogLevel::Notice, $found->getLogLevel());
    }

    /** The newest move of the item counts, finished or not, and a bulk move or another item's does not. */
    public function testTheNewestMoveOfAnItemIsFound(): void
    {
        $client = $this->client(200, '[{"id":4,"name":"MoveSeries","status":"completed","body":{"seriesId":5}},{"id":9,"name":"MoveSeries","status":"started","body":{"seriesId":5}},'
            . '{"id":7,"name":"MoveSeries","status":"failed","body":{"seriesId":5}},{"id":11,"name":"MoveSeries","status":"queued","body":{"seriesId":6}},'
            . '{"id":12,"name":"BulkMoveSeries","status":"queued","body":{"seriesId":5}},{"id":13,"name":"RescanSeries","status":"queued","body":{"seriesId":5}},{"id":14,"name":"MoveSeries"},"junk"]');

        $found = $client->newestMove(self::context(), 5);

        self::assertTrue($found->isSuccess());
        self::assertSame([9, 'MoveSeries', false], [$found->getValue()->id, $found->getValue()->name, $found->getValue()->status->isFinished()]);
        self::assertTrue($client->newestMove(self::context(), 8)->isCommandFailure());
        self::assertSame(LogLevel::Notice, $this->client(503, '')->newestMove(self::context(), 5)->getLogLevel());
    }

    public function testAQueueTheAppDoesNotAnswerIsANoticeFailure(): void
    {
        $client = $this->client(503, '');

        $found = $client->unfinishedFor(self::context(), 'RefreshSeries', 5);

        self::assertTrue($found->isCommandFailure());
        self::assertSame(LogLevel::Notice, $found->getLogLevel());
        self::assertSame([], $this->logger->messagesAt(LogLevel::Error));
    }
}
