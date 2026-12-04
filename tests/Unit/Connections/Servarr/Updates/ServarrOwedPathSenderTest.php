<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Updates;

use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrItemWrite;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Models\MediaManagerOwedPath;
use App\MediaManager\Repositories\MediaManagerOwedPathRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Covers {@see ServarrOwedPathSender}: a title that moved while Sonarr did not answer sends its
 * new folder when Sonarr next answers, and only while Sonarr still holds the item at the folder
 * the title left.
 */
#[AllowMockObjectsWithoutExpectations]
final class ServarrOwedPathSenderTest extends TestCase
{
    private const array AT_OLD = ['id' => 5, 'path' => '/remote/ANIME/Show', 'title' => 'Show', 'monitored' => true];

    private ServarrItemClient&MockObject $items;
    private MediaManagerOwedPathRepository&MockObject $owed;
    private MediaManagerSatelliteRepository&MockObject $satellites;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->items = $this->createMock(ServarrItemClient::class);
        $this->owed = $this->createMock(MediaManagerOwedPathRepository::class);
        $this->satellites = $this->createMock(MediaManagerSatelliteRepository::class);
        $this->satellites->method('holdsTitleAmongPaths')->willReturn(Result::successWithBool(false));
        $this->logger = new SpyLogger();
    }

    public function testATitleTheServiceHoldsReadsNothingOwed(): void
    {
        $this->owed->expects(self::never())->method('forItem');
        $this->items->expects(self::never())->method('putItem');

        $settled = $this->sender()->settle(self::context(), self::AT_OLD, '/local/ANIME/Show');


        self::assertTrue($settled->isSuccess());
        self::assertSame(self::AT_OLD, $settled->getValue());
    }

    public function testTheMovedTitleSendsItsFolderAndWritesFromTheAnswer(): void
    {
        $this->owes(self::row('/local/ANIME-DUB/Show'));
        $this->items->expects(self::once())->method('putItem')
            ->with(self::anything(), 5, ['path' => '/remote/ANIME-DUB/Show'] + self::AT_OLD, false)
            ->willReturn(Result::successWithObject(ServarrItemWrite::accepted(['path' => '/remote/ANIME-DUB/Show'] + self::AT_OLD)));
        $this->owed->expects(self::once())->method('forget')->with(10, 7)->willReturn(Result::successWithInt(1));

        $settled = $this->sender()->settle(self::context(), self::AT_OLD, '/local/ANIME-DUB/Show');

        self::assertTrue($settled->isSuccess());
        self::assertSame('/remote/ANIME-DUB/Show', $settled->getValue()['path']);
        self::assertTrue($this->logged('Sent the folder "/local/ANIME-DUB/Show" to Main for series 5, owed since 2026-11-11 10:00:00.'));
    }

    public function testACopyOfTheItemSendsNothingOwedByAnotherTitle(): void
    {
        $this->owes(self::row('/local/New/Show'));
        $this->items->expects(self::never())->method('putItem');
        $this->owed->expects(self::never())->method('forget');

        $settled = $this->sender()->settle(self::context(), self::AT_OLD, '/local/ANIME-DUB/Show');


        self::assertTrue($settled->isSuccess());
        self::assertSame(self::AT_OLD, $settled->getValue());
    }

    public function testAnItemTheServiceMovedItselfIsNotPointedAtTheTitle(): void
    {
        $this->owes(self::row('/local/ANIME-DUB/Show'));
        $this->items->expects(self::never())->method('putItem');
        $this->owed->expects(self::once())->method('forget')->with(10, 7)->willReturn(Result::successWithInt(1));
        $elsewhere = ['path' => '/remote/HQ/Show'] + self::AT_OLD;

        $settled = $this->sender()->settle(self::context(), $elsewhere, '/local/ANIME-DUB/Show');


        self::assertTrue($settled->isSuccess());
        self::assertSame($elsewhere, $settled->getValue());
        self::assertTrue($this->logged('Main holds series 5 at "/remote/HQ/Show", not at "/local/ANIME/Show"'));
    }

    public function testATitleStandingAtTheFolderAgainKeepsTheItem(): void
    {
        $this->satellites = $this->createMock(MediaManagerSatelliteRepository::class);
        $this->satellites->expects(self::once())->method('holdsTitleAmongPaths')
            ->with(['/local/ANIME/Show', '/local/ANIME/Show'])
            ->willReturn(Result::successWithBool(true));
        $this->owes(self::row('/local/ANIME-DUB/Show'));
        $this->items->expects(self::never())->method('putItem');
        $this->owed->expects(self::once())->method('forget')->with(10, 7)->willReturn(Result::successWithInt(1));

        $settled = $this->sender()->settle(self::context(), self::AT_OLD, '/local/ANIME-DUB/Show');


        self::assertTrue($settled->isSuccess());
        self::assertSame(self::AT_OLD, $settled->getValue());
        self::assertTrue($this->logged('A title stands at "/local/ANIME/Show" again'));
    }

    public function testAnUnansweredSendStaysOwed(): void
    {
        $this->owes(self::row('/local/ANIME-DUB/Show'));
        $this->items->method('putItem')->willReturn(Result::commandFailure('Main did not accept the series 5 update (HTTP 0): timed out'));
        $this->owed->expects(self::never())->method('forget');
        $this->owed->expects(self::once())->method('markAttempted')
            ->with(10, 7, 'Main did not accept the series 5 update (HTTP 0): timed out', self::isString())
            ->willReturn(Result::successWithInt(1));

        $settled = $this->sender()->settle(self::context(), self::AT_OLD, '/local/ANIME-DUB/Show');


        self::assertTrue($settled->isSuccess());
        self::assertSame(self::AT_OLD, $settled->getValue());
    }

    public function testARefusedSendIsDroppedWithAWarning(): void
    {
        $this->owes(self::row('/local/ANIME-DUB/Show'));
        $this->items->method('putItem')->willReturn(Result::successWithObject(ServarrItemWrite::rejected([], "Path: Folder '/remote/ANIME-DUB/Show' is not writable")));
        $this->owed->expects(self::once())->method('forget')->with(10, 7)->willReturn(Result::successWithInt(1));

        $settled = $this->sender()->settle(self::context(), self::AT_OLD, '/local/ANIME-DUB/Show');


        self::assertTrue($settled->isSuccess());
        self::assertSame(self::AT_OLD, $settled->getValue());
        self::assertSame(
            ['Main refused the folder "/local/ANIME-DUB/Show" for series 5: Path: Folder \'/remote/ANIME-DUB/Show\' is not writable. Point series 5 at that folder there.'],
            $this->logger->messagesAt(LogLevel::Warning),
        );
    }

    public function testADatabaseReadThatFailsSendsNothing(): void
    {
        $this->owed->method('forItem')->willReturn(Result::databaseFailure('locked'));
        $this->items->expects(self::never())->method('putItem');

        self::assertTrue($this->sender()->settle(self::context(), self::AT_OLD, '/local/ANIME-DUB/Show')->isFailure());
    }

    /** The sync pass sends what each connection owes, and stops at the first unanswered read. */
    public function testThePassSendsEveryOwedFolderUntilTheServiceStopsAnswering(): void
    {
        $this->owed->expects(self::once())->method('forConnection')->with(7)->willReturn(Result::successWithArray([
            self::row('/local/ANIME-DUB/Show', 10, 5),
            self::row('/local/Gone', 11, 6),
            self::row('/local/Already', 12, 8),
            self::row('/local/Later', 13, 9),
            self::row('/local/Never', 14, 10),
        ]));
        $this->items->method('findItem')->willReturnCallback(static fn(ServarrContext $context, int $id): Result => match ($id) {
            5 => Result::successWithArray(self::AT_OLD),
            6 => Result::noOp('Main no longer holds series 6.', LogLevel::Debug),
            8 => Result::successWithArray(['id' => 8, 'path' => '/remote/Already']),
            9 => Result::dependencyFailure('Main did not answer series 9: timed out'),
            default => self::fail('Read after the service stopped answering: ' . $id),
        });
        $this->items->expects(self::once())->method('putItem')
            ->willReturn(Result::successWithObject(ServarrItemWrite::accepted(['path' => '/remote/ANIME-DUB/Show'] + self::AT_OLD)));
        $forgotten = [];
        $this->owed->method('forget')->willReturnCallback(static function (int $titleId) use (&$forgotten): Result {
            $forgotten[] = $titleId;

            return Result::successWithInt(1);
        });

        self::assertSame(1, $this->sender()->sendOwed(self::context()));
        self::assertSame([10, 11, 12], $forgotten);
    }

    private function logged(string $needle): bool
    {
        foreach ($this->logger->entries as $entry) {
            if (is_string($entry['message']) && str_contains($entry['message'], $needle)) {
                return true;
            }
        }

        return false;
    }

    private function owes(MediaManagerOwedPath ...$rows): void
    {
        $this->owed->expects(self::atLeastOnce())->method('forItem')->with(7, 5)->willReturn(Result::successWithArray(array_values($rows)));
    }

    private static function row(string $titlePath, int $titleId = 10, int $remoteId = 5): MediaManagerOwedPath
    {
        $from = $remoteId === 5 ? '/local/ANIME/Show' : '/local/Old' . $remoteId;

        return new MediaManagerOwedPath($titleId, 7, $remoteId, $from, $titlePath, '2026-11-11 10:00:00', null);
    }

    private function sender(): ServarrOwedPathSender
    {
        return new ServarrOwedPathSender(
            $this->items,
            $this->owed,
            $this->satellites,
            self::createStub(ServarrContextProcessor::class),
            $this->logger,
            new ResultHandler($this->logger),
        );
    }

    private static function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/local/Show', 'http://service', 'key', 7, 'Main', [
            ['remote' => '/remote', 'local' => '/local'],
        ]);
    }
}
