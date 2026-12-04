<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Services\ConnectionRootFolderProbe;
use App\Web\Services\MediaServerFolderCheck;
use App\Web\Services\MediaServerFolderState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins each folder state, the mapping through a connection's rules, a server that fails,
 * which connections are asked, and that they are asked at once.
 *
 * Mirrors: src/Web/Services/MediaServerFolderCheck.php
 */
final class MediaServerFolderCheckTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>, MediaServerFolderState}> */
    public static function states(): iterable
    {
        yield 'the path is a server folder' => ['/media/Movies', ['/media/Movies'], MediaServerFolderState::Holds];
        yield 'the path is inside a server folder' => ['/media/Movies/Action', ['/media/Movies'], MediaServerFolderState::Holds];
        yield 'a server folder is inside the path' => ['/media', ['/media/Movies'], MediaServerFolderState::HoldsPart];
        yield 'no server folder overlaps the path' => ['/media/Movies', ['/media/Music'], MediaServerFolderState::HoldsNone];
        yield 'a sibling sharing a prefix' => ['/media/Movies', ['/media/Movies2'], MediaServerFolderState::HoldsNone];
        yield 'a server with no folders' => ['/media/Movies', [], MediaServerFolderState::HoldsNone];
        yield 'letter case and a trailing slash differ' => ['/Media/movies/', ['/media/Movies'], MediaServerFolderState::Holds];
        yield 'Windows separators' => ['Z:\\Media\\Movies', ['Z:/Media'], MediaServerFolderState::Holds];
        yield 'a holding folder outranks a partial one' => ['/media/Movies', ['/media/Movies/Action', '/media'], MediaServerFolderState::Holds];
    }

    /** @param list<string> $folders */
    #[DataProvider('states')]
    public function testStateFor(string $path, array $folders, MediaServerFolderState $expected): void
    {
        self::assertSame($expected, MediaServerFolderCheck::stateFor($path, $folders));
    }

    public function testTheStatesAreTheStringsTheDialogReads(): void
    {
        self::assertSame(
            ['holds', 'holds part', 'holds none', 'unknown'],
            array_map(static fn(MediaServerFolderState $state): string => $state->value, MediaServerFolderState::cases()),
        );
    }

    public function testEveryUsableMediaServerAnswersInRegistryOrder(): void
    {
        $check = $this->check(
            [
                self::connection('plex_main', 'plex'),
                self::connection('sonarr', 'sonarr'),
                self::connection('plex_music', 'plex'),
                self::connection('plex_off', 'plex', enabled: false),
                self::connection('jellyfin_main', 'jellyfin'),
            ],
            [
                'plex_main'     => Result::successWithArray(['/media/Videos/Movies', '/media/Series']),
                'plex_music'    => Result::successWithArray(['/media/Music']),
                'jellyfin_main' => Result::successWithArray(['/media/Videos/Movies']),
            ],
        );

        $result = $check->forPath('/media/Videos');

        self::assertTrue($result->isSuccess());
        self::assertSame([
            ['id' => 'plex_main', 'state' => 'holds part', 'reason' => ''],
            ['id' => 'plex_music', 'state' => 'holds none', 'reason' => ''],
            ['id' => 'jellyfin_main', 'state' => 'holds part', 'reason' => ''],
        ], $result->getValue());
    }

    /** A server folder that overlaps the path only once the connection's mapping translates it. */
    public function testAServerFolderIsComparedAfterItsMapping(): void
    {
        $mapped = self::connection('plex_main', 'plex', [['remote' => '/data', 'local' => 'Z:\\Media']]);
        $unmapped = self::connection('emby_main', 'emby');
        $check = $this->check([$mapped, $unmapped], [
            'plex_main' => Result::successWithArray(['/data/Movies']),
            'emby_main' => Result::successWithArray(['/data/Movies']),
        ]);

        $result = $check->forPath('Z:\\Media\\Movies\\Action');

        self::assertTrue($result->isSuccess());
        self::assertSame([
            ['id' => 'plex_main', 'state' => 'holds', 'reason' => ''],
            ['id' => 'emby_main', 'state' => 'holds none', 'reason' => ''],
        ], $result->getValue());
    }

    /** One remote folder with two local routes holds a path under either of them. */
    public function testEveryLocalRouteOfAFolderIsCompared(): void
    {
        $connection = self::connection('plex_main', 'plex', [
            ['remote' => '/data', 'local' => 'Z:/Media'],
            ['remote' => '/data', 'local' => '//nas/media'],
        ]);
        $check = $this->check([$connection], ['plex_main' => Result::successWithArray(['/data/Movies'])]);

        $folders = $check->heldFolders($connection);

        self::assertTrue($folders->isSuccess());
        self::assertSame(['Z:/Media/Movies', '//nas/media/Movies'], $folders->getValue());
        $answer = $check->forPath('//nas/media/Movies');
        self::assertTrue($answer->isSuccess());
        self::assertSame('holds', $answer->getValue()[0]['state']);
    }

    /** A server that fails is unknown with its reason, and the others still answer. */
    public function testAServerThatFailsIsUnknownWithItsReason(): void
    {
        $check = $this->check(
            [self::connection('plex_main', 'plex'), self::connection('jellyfin_main', 'jellyfin')],
            [
                'plex_main'     => Result::invalidArgumentFailure('Plex could not be reached.', LogLevel::Debug),
                'jellyfin_main' => Result::successWithArray(['/media/Movies']),
            ],
        );

        $result = $check->forPath('/media/Movies');

        self::assertTrue($result->isSuccess());
        self::assertSame([
            ['id' => 'plex_main', 'state' => 'unknown', 'reason' => 'Plex could not be reached.'],
            ['id' => 'jellyfin_main', 'state' => 'holds', 'reason' => ''],
        ], $result->getValue());
    }

    /** The servers are asked in one call, which sends every request at once with the check's own connect timeout. */
    public function testEveryServerIsAskedAtOnceWithTheChecksConnectTimeout(): void
    {
        $servers = [self::connection('plex_main', 'plex'), self::connection('jellyfin_main', 'jellyfin')];
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn([$servers[0], self::connection('sonarr', 'sonarr'), $servers[1]]);
        $probe = $this->createMock(ConnectionRootFolderProbe::class);
        $probe->expects(self::never())->method('rootsFor');
        $probe->expects(self::once())->method('rootsForEach')
            ->with($servers, SettingsRegistry::MEDIA_SERVER_FOLDER_CHECK_CONNECT_TIMEOUT_SECONDS)
            ->willReturn([Result::successWithArray(['/media/Movies']), Result::invalidArgumentFailure('The media server could not be reached.', LogLevel::Debug)]);

        $result = (new MediaServerFolderCheck($registry, $probe, self::createStub(ResultHandler::class)))->forPath('/media/Movies');

        self::assertTrue($result->isSuccess());

        self::assertSame([
            ['id' => 'plex_main', 'state' => 'holds', 'reason' => ''],
            ['id' => 'jellyfin_main', 'state' => 'unknown', 'reason' => 'The media server could not be reached.'],
        ], $result->getValue());
    }

    /** One server compared with many paths asks it once, with the check's connect timeout, and keeps the paths' order. */
    public function testOneServerIsAskedOnceForEveryPath(): void
    {
        $connection = self::connection('plex_new', 'plex', [['remote' => '/data', 'local' => '/media']]);
        $probe = $this->createMock(ConnectionRootFolderProbe::class);
        $probe->expects(self::never())->method('rootsFor');
        $probe->expects(self::once())->method('rootsForEach')
            ->with([$connection], SettingsRegistry::MEDIA_SERVER_FOLDER_CHECK_CONNECT_TIMEOUT_SECONDS)
            ->willReturn([Result::successWithArray(['/data/Videos/Movies', '/data/Series'])]);
        $check = new MediaServerFolderCheck(self::createStub(ConnectionRegistry::class), $probe, self::createStub(ResultHandler::class));

        $result = $check->forConnection($connection, ['/media/Videos', '/media/Series/Drama', '/media/Music']);

        self::assertTrue($result->isSuccess());
        self::assertSame([
            ['path' => '/media/Videos', 'state' => 'holds part', 'reason' => ''],
            ['path' => '/media/Series/Drama', 'state' => 'holds', 'reason' => ''],
            ['path' => '/media/Music', 'state' => 'holds none', 'reason' => ''],
        ], $result->getValue());
    }

    /** A server that fails leaves every path unknown with its reason, and the check still succeeds. */
    public function testEveryPathIsUnknownWhenTheServerFails(): void
    {
        $connection = self::connection('plex_new', 'plex');
        $check = $this->check([$connection], ['plex_new' => Result::invalidArgumentFailure('Plex could not be reached.', LogLevel::Debug)]);

        $result = $check->forConnection($connection, ['/media/Videos', '/media/Series']);

        self::assertTrue($result->isSuccess());
        self::assertSame([
            ['path' => '/media/Videos', 'state' => 'unknown', 'reason' => 'Plex could not be reached.'],
            ['path' => '/media/Series', 'state' => 'unknown', 'reason' => 'Plex could not be reached.'],
        ], $result->getValue());
    }

    public function testABlankPathIsRefusedWithoutAskingAnyServer(): void
    {
        $probe = $this->createMock(ConnectionRootFolderProbe::class);
        $probe->expects(self::never())->method('rootsFor');
        $probe->expects(self::never())->method('rootsForEach');
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn([self::connection('plex_main', 'plex')]);
        $check = new MediaServerFolderCheck($registry, $probe, self::createStub(ResultHandler::class));

        $result = $check->forPath('  ');

        self::assertTrue($result->isFailure());
        self::assertSame('Enter a folder path.', $result->getMessage());
    }

    public function testNoMediaServerAnswersWithAnEmptyList(): void
    {
        $result = $this->check([self::connection('sonarr', 'sonarr')], [])->forPath('/media/Movies');

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    /**
     * @param list<Connection> $connections
     * @param array<string, Result<list<string>>> $roots what each connection id reports
     */
    private function check(array $connections, array $roots): MediaServerFolderCheck
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn($connections);
        $answer = static fn(Connection $connection): Result => $roots[$connection->id]
            ?? Result::invalidArgumentFailure('Not asked in this case: ' . $connection->id, LogLevel::Debug);
        $probe = self::createStub(ConnectionRootFolderProbe::class);
        $probe->method('rootsFor')->willReturnCallback($answer);
        $probe->method('rootsForEach')->willReturnCallback(static function (array $connections) use ($answer): array {
            $answers = [];
            foreach ($connections as $connection) {
                self::assertInstanceOf(Connection::class, $connection);
                $answers[] = $answer($connection);
            }

            return $answers;
        });

        return new MediaServerFolderCheck($registry, $probe, self::createStub(ResultHandler::class));
    }

    /** @param list<array{remote: string, local: string}> $pathMappings */
    private static function connection(string $id, string $type, array $pathMappings = [], bool $enabled = true): Connection
    {
        return new Connection($id, $id, $type, $enabled, $type . '.test', 32400, false, '', 'test-key', '', $pathMappings);
    }
}
