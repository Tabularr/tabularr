<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\PortHolder;
use App\Core\Net\PortSocket;
use App\Core\Net\PortSocketTable;
use App\Core\Net\ServerPortCheck;
use PHPUnit\Framework\TestCase;

final class ServerPortCheckTest extends TestCase
{
    /** How many times the system's table was read. */
    private int $reads = 0;

    /** Who holds every socket the fake table lists. */
    private int $owner = 1;

    /** Whether the next transfer opened a new connection. */
    private bool $newConnection = true;

    private function check(): ServerPortCheck
    {
        $table = new class ($this) implements PortSocketTable {
            public function __construct(private readonly ServerPortCheckTest $test) {}

            public function onPort(int $port): array
            {
                return $this->test->sockets($port);
            }

            public function isServer(int $owner): bool
            {
                return $owner === 1;
            }
        };

        return new ServerPortCheck(new PortHolder($table), fn(mixed $_handle): bool => $this->newConnection);
    }

    /** @return list<PortSocket> */
    public function sockets(int $port): array
    {
        $this->reads++;

        return [new PortSocket(true, '::', $port, '', 0, $this->owner), new PortSocket(false, '127.0.0.1', $port, '127.0.0.1', 50000, $this->owner)];
    }

    private static function pass(): \Closure
    {
        return static fn(mixed $_handle, string $_ip, string $_localIp, int $_port, int $_localPort): int => CURL_PREREQFUNC_OK;
    }

    public function testAConnectionToAnotherProgramOnTheHubPortIsAbortedBeforeTheRequest(): void
    {
        $this->owner = 2;
        $refusal = null;

        $verdict = $this->check()->hook(self::pass(), $refusal)(null, '127.0.0.1', '127.0.0.1', 7676, 50000);

        self::assertSame(CURL_PREREQFUNC_ABORT, $verdict);
        self::assertSame('Another program holds port 7676 on this computer, so nothing was sent to it.', $refusal);
    }

    public function testAConnectionToTheServerGoesAhead(): void
    {
        $refusal = null;

        self::assertSame(CURL_PREREQFUNC_OK, $this->check()->hook(self::pass(), $refusal)(null, '127.0.0.1', '127.0.0.1', 7676, 50000));
        self::assertNull($refusal);
    }

    public function testTheFirstRuleRefusingSkipsTheSystemAndKeepsItsReason(): void
    {
        $refusal = null;
        $first = static function (mixed $_handle, string $_ip, string $_localIp, int $_port, int $_localPort) use (&$refusal): int {
            $refusal = 'first rule';

            return CURL_PREREQFUNC_ABORT;
        };

        self::assertSame(CURL_PREREQFUNC_ABORT, $this->check()->hook($first, $refusal)(null, '127.0.0.1', '127.0.0.1', 7676, 50000));
        self::assertSame('first rule', $refusal);
        self::assertSame(0, $this->reads);
    }

    public function testAHubOnAnotherMachineIsNotJudged(): void
    {
        $this->owner = 2;

        self::assertNull($this->check()->refusal(null, '192.0.2.5', 7676, 50000));
        self::assertSame(0, $this->reads);
    }

    public function testAReusedConnectionIsNotAskedAgainAndANewOneIs(): void
    {
        $check = $this->check();
        self::assertNull($check->refusal(null, '127.0.0.1', 7676, 50000));

        $this->newConnection = false;
        $this->owner = 2;
        self::assertNull($check->refusal(null, '127.0.0.1', 7676, 50000));
        self::assertSame(1, $this->reads);

        $this->newConnection = true;
        self::assertNotNull($check->refusal(null, '127.0.0.1', 7676, 50000));
        self::assertSame(2, $this->reads);
    }

    public function testARefusedConnectionIsAskedAgainEvenWhenReused(): void
    {
        $check = $this->check();
        $this->owner = 2;
        self::assertNotNull($check->refusal(null, '127.0.0.1', 7676, 50000));

        $this->newConnection = false;
        $this->owner = 1;
        self::assertNull($check->refusal(null, '127.0.0.1', 7676, 50000));
        self::assertSame(2, $this->reads);
    }
}
