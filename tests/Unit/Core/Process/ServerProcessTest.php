<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Lifecycle\LaunchId;
use App\Core\Process\ServerProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Fences {@see ServerProcess}: which process a runner belongs to, how that crosses the
 * environment, and what proves the server has ended.
 */
final class ServerProcessTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv(ServerProcess::PID_ENV);
        putenv(ServerProcess::START_MARK_ENV);
        parent::tearDown();
    }

    /** A server SAPI is the server, whatever its environment says. */
    #[DataProvider('serverSapis')]
    public function testAServerSapiNamesItsOwnProcess(string $sapi): void
    {
        putenv(ServerProcess::PID_ENV . '=4242');

        $server = ServerProcess::current($sapi, static fn(int $pid): string => 'mark-of-' . $pid);

        self::assertEquals(new ServerProcess((int) getmypid(), 'mark-of-' . getmypid()), $server);
    }

    /** @return iterable<string, array{string}> */
    public static function serverSapis(): iterable
    {
        yield 'FrankenPHP' => ['frankenphp'];
        yield 'the development server' => ['cli-server'];
    }

    /** A server SAPI that cannot read its own mark hands over the pid alone. */
    public function testAServerThatCannotReadItsMarkHandsOverThePidAlone(): void
    {
        self::assertEquals(new ServerProcess((int) getmypid(), ''), ServerProcess::current('frankenphp', static fn(int $pid): ?string => null));
    }

    /** A CLI belongs to the server its environment names, which is how a runner and its task workers learn it. */
    public function testACliReadsTheServerFromItsEnvironment(): void
    {
        putenv(ServerProcess::PID_ENV . '=4242');
        putenv(ServerProcess::START_MARK_ENV . '=boot:17');

        self::assertEquals(new ServerProcess(4242, 'boot:17'), ServerProcess::current('cli'));
    }

    /** The pid alone answers as {@see ServerProcess::current()} does, in the server and in the processes it starts. */
    public function testThePidAloneNamesTheSameServer(): void
    {
        putenv(ServerProcess::PID_ENV . '=4242');

        self::assertSame((int) getmypid(), ServerProcess::currentPid('frankenphp'));
        self::assertSame((int) getmypid(), ServerProcess::currentPid('cli-server'));
        self::assertSame(4242, ServerProcess::currentPid('cli'));

        putenv(ServerProcess::PID_ENV);
        self::assertNull(ServerProcess::currentPid('cli'));
    }

    /** The launch key is the supervisor's launch id, shared by the server and its runner, else the server's pid. */
    public function testTheLaunchKeyIsTheLaunchIdOrElseTheServersPid(): void
    {
        putenv(ServerProcess::PID_ENV . '=4242');
        LaunchId::overrideForTests('6c8e76ff081348c9885d10ca0952b775');
        try {
            self::assertSame('6c8e76ff081348c9885d10ca0952b775', ServerProcess::launchKey('frankenphp'));
            self::assertSame('6c8e76ff081348c9885d10ca0952b775', ServerProcess::launchKey('cli'));

            LaunchId::overrideForTests('');
            self::assertSame('pid:' . getmypid(), ServerProcess::launchKey('cli-server'));
            self::assertSame('pid:4242', ServerProcess::launchKey('cli'));
        } finally {
            LaunchId::overrideForTests(null);
        }
    }

    /** A CLI no server started belongs to none. */
    public function testACliWithNoServerInItsEnvironmentBelongsToNone(): void
    {
        self::assertNull(ServerProcess::current('cli'));
    }

    /** Only a positive pid names a server. */
    #[DataProvider('pidsThatNameNoServer')]
    public function testAMalformedPidNamesNoServer(string $pid): void
    {
        putenv(ServerProcess::PID_ENV . '=' . $pid);

        self::assertNull(ServerProcess::fromEnvironment());
    }

    /** @return iterable<string, array{string}> */
    public static function pidsThatNameNoServer(): iterable
    {
        yield 'empty' => [''];
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'not a number' => ['abc'];
    }

    /** What a server hands over is what the child reads back. */
    public function testTheEnvironmentRoundTrips(): void
    {
        $server = new ServerProcess(4242, 'windows:133000000000000000');
        foreach ($server->environment() as $name => $value) {
            putenv($name . '=' . $value);
        }

        self::assertEquals($server, ServerProcess::fromEnvironment());
    }

    /**
     * @param ?bool $alive What the pid probe answers.
     * @param ?string $markNow What the pid's start mark reads now.
     */
    #[DataProvider('endings')]
    public function testHasEnded(string $recordedMark, ?bool $alive, ?string $markNow, ?bool $expected): void
    {
        $server = new ServerProcess(4242, $recordedMark);

        self::assertSame($expected, $server->hasEnded(static fn(int $pid): ?bool => $alive, static fn(int $pid): ?string => $markNow));
    }

    /** @return iterable<string, array{string, ?bool, ?string, ?bool}> */
    public static function endings(): iterable
    {
        yield 'the pid runs nothing' => ['boot:17', false, null, true];
        yield 'nobody can tell' => ['boot:17', null, 'boot:17', null];
        yield 'the same process runs' => ['boot:17', true, 'boot:17', false];
        yield 'a later process has the pid' => ['boot:17', true, 'boot:99', true];
        yield 'no mark was recorded' => ['', true, 'boot:99', false];
        yield 'the mark cannot be read now' => ['boot:17', true, null, null];
        yield 'the mark reads empty now' => ['boot:17', true, '', null];
        yield 'no mark was recorded and none can be read' => ['', true, null, false];
    }

    /** The runner reads the mark of a server that handed over its pid alone, while that server runs. */
    public function testTheMarkIsReadOnlyWhenMissingAndTheServerRuns(): void
    {
        $mark = static fn(int $pid): string => 'boot:7';

        self::assertEquals(new ServerProcess(4242, 'boot:7'), (new ServerProcess(4242, ''))->withStartMarkRead(static fn(int $pid): bool => true, $mark));
        self::assertEquals(new ServerProcess(4242, 'boot:1'), (new ServerProcess(4242, 'boot:1'))->withStartMarkRead(static fn(int $pid): bool => true, $mark));
        self::assertEquals(new ServerProcess(4242, ''), (new ServerProcess(4242, ''))->withStartMarkRead(static fn(int $pid): bool => false, $mark));
    }
}
