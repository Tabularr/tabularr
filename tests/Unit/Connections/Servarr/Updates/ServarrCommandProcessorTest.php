<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Updates;

use App\Connections\Servarr\Clients\ServarrCommandClient;
use App\Connections\Servarr\Clients\ServarrCommandWaiter;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrRenamePreviewClient;
use App\Connections\Servarr\Models\ServarrCommand;
use App\Connections\Servarr\Models\ServarrCommandStatus;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Drives the POST /command assemblers. The fire-and-forget ones mock only the HTTP
 * boundary and assert the exact URL + payload the processor hands to it, and that the boolean
 * return follows the response's `ok` flag.
 */
final class ServarrCommandProcessorTest extends TestCase
{
    /**
     * @param array{ok?: bool, status?: int, error?: ?string} $response
     * @return array{client: HttpClient&MockObject, sent: array{url: string, headers: array<array-key, mixed>, body: array<array-key, mixed>}}
     */
    private function recordingClient(array $response): array
    {
        $full = [
            'ok'     => $response['ok'] ?? true,
            'status' => $response['status'] ?? 200,
            'body'   => '',
            'error'  => $response['error'] ?? null,
        ];

        $sent = ['url' => '', 'headers' => [], 'body' => []];
        /** @var HttpClient&MockObject $client */
        $client = self::createStub(HttpClient::class);
        $client->method('post')->willReturnCallback(
            function (string $url, array $headers, array $jsonBody = []) use (&$sent, $full): array {
                $sent['url'] = $url;
                $sent['headers'] = $headers;
                $sent['body'] = $jsonBody;
                return $full;
            },
        );

        return ['client' => $client, 'sent' => &$sent];
    }

    private function processor(
        LoggerInterface $logger,
        HttpClient $http,
        ?ServarrCommandClient $commandClient = null,
        ?ServarrCommandWaiter $waiter = null,
        ?ServarrRenamePreviewClient $previews = null,
        ?ServarrFilesClient $files = null,
    ): ServarrCommandProcessor {
        return new ServarrCommandProcessor(
            $logger,
            $http,
            new ResultHandler(new SpyLogger()),
            $commandClient ?? self::createStub(ServarrCommandClient::class),
            $waiter ?? self::createStub(ServarrCommandWaiter::class),
            $previews ?? self::createStub(ServarrRenamePreviewClient::class),
            $files ?? self::createStub(ServarrFilesClient::class),
        );
    }

    /**
     * A processor whose command client records the payload and answers with command 9, and
     * whose waiter answers with the given result.
     *
     * @param Result<ServarrCommandStatus> $waited
     * @param array<array-key, mixed> $sentPayload
     */
    private function waitingProcessor(
        Result $waited,
        array &$sentPayload,
        ServarrRenamePreviewClient $previews,
        ServarrFilesClient $files,
    ): ServarrCommandProcessor {
        $commandClient = self::createStub(ServarrCommandClient::class);
        $commandClient->method('send')->willReturnCallback(
            static function (ServarrContext $context, array $payload) use (&$sentPayload): Result {
                $sentPayload = $payload;
                return Result::successWithObject(new ServarrCommand(9, Cast::toString($payload['name']), ServarrCommandStatus::Queued));
            },
        );
        $waiter = self::createStub(ServarrCommandWaiter::class);
        $waiter->method('wait')->willReturn($waited);

        return $this->processor(new SpyLogger(), self::createStub(HttpClient::class), $commandClient, $waiter, $previews, $files);
    }

    public function testRescanAndWaitSendsTheRescanAndDropsTheItemCachesWhenItCompletes(): void
    {
        $sent = [];
        $previews = $this->createMock(ServarrRenamePreviewClient::class);
        $previews->expects($this->once())->method('invalidate')->with($this->anything(), 77);
        $files = $this->createMock(ServarrFilesClient::class);
        $files->expects($this->once())->method('invalidate')->with($this->anything(), 77);
        $sut = $this->waitingProcessor(Result::successWithObject(ServarrCommandStatus::Completed), $sent, $previews, $files);

        $result = $sut->rescanAndWait($this->context('sonarr'), 77);

        self::assertTrue($result->isSuccess());
        self::assertSame(['name' => 'RescanSeries', 'seriesId' => 77], $sent);
    }

    public function testRescanEverythingSendsTheRescanWithNoIdAndDoesNotWait(): void
    {
        $sent = [];
        $waiter = $this->createMock(ServarrCommandWaiter::class);
        $waiter->expects($this->never())->method('wait');
        $commandClient = self::createStub(ServarrCommandClient::class);
        $commandClient->method('send')->willReturnCallback(
            static function (ServarrContext $context, array $payload) use (&$sent): Result {
                $sent = $payload;
                return Result::successWithObject(new ServarrCommand(9, 'RescanMovie', ServarrCommandStatus::Queued));
            },
        );
        $sut = $this->processor(new SpyLogger(), self::createStub(HttpClient::class), $commandClient, $waiter);

        self::assertTrue($sut->rescanEverything($this->context('radarr'))->isSuccess());
        self::assertSame(['name' => 'RescanMovie'], $sent);
        self::assertTrue($sut->rescanEverything($this->context('lidarr'))->isSuccess());
        self::assertSame(['name' => 'RescanFolders'], $sent, 'Lidarr rescans every root folder when no folders are named.');
    }

    public function testRenameFilesAndWaitSendsTheFileIdsAsAList(): void
    {
        $sent = [];
        $sut = $this->waitingProcessor(
            Result::successWithObject(ServarrCommandStatus::Completed),
            $sent,
            self::createStub(ServarrRenamePreviewClient::class),
            self::createStub(ServarrFilesClient::class),
        );

        self::assertTrue($sut->renameFilesAndWait($this->context('radarr'), 42, [3 => 101, 8 => 202])->isSuccess());

        self::assertSame(['name' => 'RenameFiles', 'movieId' => 42, 'files' => [101, 202]], $sent);
    }

    public function testAWaitThatFailsKeepsTheCaches(): void
    {
        $sent = [];
        $previews = $this->createMock(ServarrRenamePreviewClient::class);
        $previews->expects($this->never())->method('invalidate');
        $files = $this->createMock(ServarrFilesClient::class);
        $files->expects($this->never())->method('invalidate');
        $sut = $this->waitingProcessor(Result::commandFailure('ended as failed'), $sent, $previews, $files);

        $result = $sut->rescanAndWait($this->context('sonarr'), 77);

        self::assertTrue($result->isFailure());
    }

    /** The wait is on the move itself, and any other end than a finished one fails with its reason. */
    public function testTheNewestMoveOfTheItemIsWaitedOn(): void
    {
        $move = new ServarrCommand(9, 'MoveSeries', ServarrCommandStatus::Started);
        $commandClient = $this->createMock(ServarrCommandClient::class);
        $commandClient->expects(self::exactly(2))->method('newestMove')->with(self::anything(), 77)->willReturn(Result::successWithObject($move));
        $waiter = $this->createMock(ServarrCommandWaiter::class);
        $waiter->expects(self::exactly(2))->method('wait')->with(self::anything(), $move)
            ->willReturn(Result::successWithObject(ServarrCommandStatus::Completed), Result::runtimeFailure('still started after 600 seconds'));
        $sut = $this->processor(new SpyLogger(), self::createStub(HttpClient::class), $commandClient, $waiter);

        self::assertTrue($sut->awaitMove($this->context('sonarr'), 77)->isSuccess());
        $late = $sut->awaitMove($this->context('sonarr'), 77);
        self::assertTrue($late->isFailure());
        self::assertSame('still started after 600 seconds', $late->getMessage());
    }

    public function testAMoveThatIsNotListedIsNotWaitedOn(): void
    {
        $commandClient = self::createStub(ServarrCommandClient::class);
        $commandClient->method('newestMove')->willReturn(Result::commandFailure('Main lists no move of series ID 77.'));
        $waiter = $this->createMock(ServarrCommandWaiter::class);
        $waiter->expects(self::never())->method('wait');

        $result = $this->processor(new SpyLogger(), self::createStub(HttpClient::class), $commandClient, $waiter)->awaitMove($this->context('sonarr'), 77);

        self::assertSame('Main lists no move of series ID 77.', $result->getMessage());
        self::assertTrue($result->isFailure());
    }

    public function testACommandThatIsRefusedIsNotWaitedOn(): void
    {
        $commandClient = self::createStub(ServarrCommandClient::class);
        $commandClient->method('send')->willReturn(Result::commandFailure('POST /command failed: HTTP 400'));
        $waiter = $this->createMock(ServarrCommandWaiter::class);
        $waiter->expects($this->never())->method('wait');
        $sut = $this->processor(new SpyLogger(), self::createStub(HttpClient::class), $commandClient, $waiter);

        $result = $sut->rescanAndWait($this->context('sonarr'), 77);

        self::assertTrue($result->isCommandFailure());
    }

    private function context(string $type = 'sonarr', string $baseUrl = 'http://host'): ServarrContext
    {
        /** @phpstan-ignore argument.type */
        return new ServarrContext(ServarrTypeMeta::forType($type), '/titles/Show', $baseUrl, 'api-key');
    }

    public function testSendRescanCommandPostsIdFieldKeyedPayloadAndReturnsTrue(): void
    {
        $rec = $this->recordingClient(['ok' => true]);
        $sut = $this->processor(self::createStub(LoggerInterface::class), $rec['client']);

        $result = $sut->sendRescanCommand($this->context('sonarr'), 77, 'RescanSeries');

        self::assertTrue($result);
        self::assertSame('http://host/api/v3/command', $rec['sent']['url']);
        self::assertSame([
            'name'     => 'RescanSeries',
            'seriesId' => 77,
        ], $rec['sent']['body']);
        self::assertContains('X-Api-Key: api-key', $rec['sent']['headers']);
    }

    public function testSendRescanCommandUsesRadarrIdFieldMovieId(): void
    {
        $rec = $this->recordingClient(['ok' => true]);
        $sut = $this->processor(self::createStub(LoggerInterface::class), $rec['client']);

        $sut->sendRescanCommand($this->context('radarr'), 42, 'RescanMovie');

        self::assertSame([
            'name'    => 'RescanMovie',
            'movieId' => 42,
        ], $rec['sent']['body']);
    }

    public function testSendRescanCommandReturnsFalseAndLogsWhenResponseNotOk(): void
    {
        $rec = $this->recordingClient(['ok' => false, 'status' => 500, 'error' => 'boom']);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')
            ->with($this->stringContains('Sonarr at host answered with an error of its own. POST http://host/api/v3/command: boom'));

        $sut = $this->processor($logger, $rec['client']);

        self::assertFalse($sut->sendRescanCommand($this->context(), 1, 'RescanSeries'));
    }

    public function testSendFolderRescanCommandPostsLidarrFoldersPayload(): void
    {
        $rec = $this->recordingClient(['ok' => true]);
        $sut = $this->processor(self::createStub(LoggerInterface::class), $rec['client']);

        $result = $sut->sendFolderRescanCommand(
            $this->context('lidarr'),
            ['/music/Artist/Old Album', '/music/Artist/New Album'],
        );

        self::assertTrue($result);
        self::assertSame('http://host/api/v1/command', $rec['sent']['url']);
        self::assertSame([
            'name' => 'RescanFolders',
            'folders' => ['/music/Artist/Old Album', '/music/Artist/New Album'],
            'addNewArtists' => false,
        ], $rec['sent']['body']);
    }

    /**
     * Lidarr adds an artist it does not hold whose files a rescan finds. A rescan Tabularr sends by itself says
     * that it adds none, and one a person asked for is the request as it was, which leaves that to Lidarr.
     */
    public function testARescanThatIsWaitedForAddsAnArtistOnlyWhenAPersonAskedForIt(): void
    {
        $sent = [];
        $client = self::createStub(ServarrCommandClient::class);
        $client->method('send')->willReturnCallback(static function (ServarrContext $context, array $payload) use (&$sent): Result {
            $sent[] = $payload;

            return Result::successWithObject(new ServarrCommand(9, 'RescanFolders', ServarrCommandStatus::Queued));
        });
        $waiter = self::createStub(ServarrCommandWaiter::class);
        $waiter->method('wait')->willReturn(Result::successWithObject(ServarrCommandStatus::Completed));
        $processor = $this->processor(new SpyLogger(), self::createStub(HttpClient::class), $client, $waiter);

        self::assertTrue($processor->rescanFoldersAndWait($this->context('lidarr'), ['/music/A'], mayAddArtists: false)->isSuccess());
        self::assertTrue($processor->rescanFoldersAndWait($this->context('lidarr'), ['/music/A'], mayAddArtists: true)->isSuccess());

        self::assertSame([
            ['name' => 'RescanFolders', 'folders' => ['/music/A'], 'addNewArtists' => false],
            ['name' => 'RescanFolders', 'folders' => ['/music/A']],
        ], $sent);
    }

    /** A folder command sends authentication and a list-shaped operand. */
    public function testAFolderCommandSendsItsKeyAndFolderList(): void
    {
        $http = $this->createMock(HttpClient::class);
        $calls = [];
        $http->expects(self::once())->method('post')->willReturnCallback(
            static function (string $url, array $headers, array $payload) use (&$calls): array {
                $calls[] = [$url, $headers, $payload];
                return ['ok' => true, 'status' => 202, 'body' => '', 'error' => null];
            },
        );
        $processor = $this->processor(new SpyLogger(), $http);
        self::assertTrue($processor->sendFolderRescanCommand($this->context('lidarr'), ['/music/A', '/music/B']));
        self::assertSame([
            ['http://host/api/v1/command', ['X-Api-Key: api-key', 'Content-Type: application/json'], ['name' => 'RescanFolders', 'folders' => ['/music/A', '/music/B'], 'addNewArtists' => false]],
        ], $calls);
    }

}
