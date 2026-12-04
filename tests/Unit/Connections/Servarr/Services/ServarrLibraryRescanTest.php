<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\Models\ServarrCommand;
use App\Connections\Servarr\Models\ServarrCommandStatus;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\ServarrLibraryRescan;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;

/** A Sonarr, Radarr or Lidarr library rescan sends one command and answers with the noun it counts titles in. */
final class ServarrLibraryRescanTest extends TestCase
{
    public function testItSendsTheRescanAndAnswersWithTheEntityLabel(): void
    {
        $commands = $this->createMock(ServarrCommandProcessor::class);
        $commands->expects(self::once())->method('rescanEverything')
            ->with(self::callback(static fn(ServarrContext $context): bool => $context->getType() === 'sonarr' && $context->getConnectionName() === 'TV'))
            ->willReturn(Result::successWithObject(new ServarrCommand(5, 'RescanSeries', ServarrCommandStatus::Queued), 'Sent.'));

        $sent = $this->rescan($commands)->rescanLibrary(self::connection('sonarr'));

        self::assertSame(['sonarr', 'radarr', 'lidarr'], $this->rescan($commands)->types());
        self::assertTrue($sent->isSuccess());
        self::assertSame(['series', 'Sent.'], [$sent->getValue(), $sent->getMessage()]);
    }

    public function testLidarrSendsItsFolderRescanAndAnswersInArtists(): void
    {
        $commands = $this->createMock(ServarrCommandProcessor::class);
        $commands->expects(self::once())->method('rescanEverything')
            ->with(self::callback(static fn(ServarrContext $context): bool => $context->getType() === 'lidarr' && $context->getRescanCommand() === 'RescanFolders'))
            ->willReturn(Result::successWithObject(new ServarrCommand(7, 'RescanFolders', ServarrCommandStatus::Queued), 'Sent.'));

        $sent = $this->rescan($commands)->rescanLibrary(self::connection('lidarr'));

        self::assertTrue($sent->isSuccess());
        self::assertSame(['artist', 'Sent.'], [$sent->getValue(), $sent->getMessage()]);
    }

    public function testAConnectionWithNoAddressIsANoOpThatSendsNothing(): void
    {
        $commands = $this->createMock(ServarrCommandProcessor::class);
        $commands->expects(self::never())->method('rescanEverything');

        $sent = $this->rescan($commands, '')->rescanLibrary(self::connection('radarr'));

        self::assertTrue($sent->isNoOp());
        self::assertSame('TV has no address to send to.', $sent->getMessage());
    }

    public function testARefusedCommandIsReturnedAsItsFailure(): void
    {
        $failure = Result::commandFailure('HTTP 401');
        $commands = self::createStub(ServarrCommandProcessor::class);
        $commands->method('rescanEverything')->willReturn($failure);

        self::assertSame($failure, $this->rescan($commands)->rescanLibrary(self::connection('radarr')));
    }

    /** The first unfinished move names the move running, and none is an empty name. */
    public function testRunningMoveNamesTheFirstUnfinishedMove(): void
    {
        $commands = self::createStub(ServarrCommandProcessor::class);
        $commands->method('unfinishedMoves')->willReturn(Result::successWithArray(['MoveMovie', 'BulkMoveMovie']), Result::successWithArray([]));

        self::assertSame('MoveMovie', $this->rescan($commands)->runningMove(self::connection('radarr'))->getValue());
        self::assertSame('', $this->rescan($commands)->runningMove(self::connection('radarr'))->getValue());
    }

    public function testRunningMoveReturnsAnUnreadQueueAsItsFailure(): void
    {
        $failure = Result::commandFailure('HTTP 503');
        $commands = self::createStub(ServarrCommandProcessor::class);
        $commands->method('unfinishedMoves')->willReturn($failure);

        self::assertSame($failure, $this->rescan($commands)->runningMove(self::connection('sonarr')));
        self::assertTrue($this->rescan($commands, '')->runningMove(self::connection('sonarr'))->isNoOp());
    }

    private function rescan(ServarrCommandProcessor $commands, string $baseUrl = 'http://host:8989'): ServarrLibraryRescan
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('buildConnectionBaseUrl')->willReturn($baseUrl);

        return new ServarrLibraryRescan(new ServarrConnectionContextFactory($registry), $commands);
    }

    private static function connection(string $type): Connection
    {
        return new Connection($type . '_main', 'TV', $type, true, 'host', 8989, false, '', 'key', '');
    }
}
