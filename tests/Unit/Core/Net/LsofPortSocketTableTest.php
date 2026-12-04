<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Models\Result;
use App\Core\Net\LsofPortSocketTable;
use App\Core\Net\PortHolder;
use App\Core\Process\CommandLine;
use PHPUnit\Framework\TestCase;

final class LsofPortSocketTableTest extends TestCase
{
    /**
     * `lsof -nP -a -u 501 -iTCP:47676 -F pnT` on macOS 27.2, captured 2026-12-02 with a Python
     * listener on `::` with IPV6_V6ONLY off and one connection to it over each family.
     */
    private const string CAPTURED = <<<'LSOF'
        p70254
        f3
        n*:47676
        TST=LISTEN
        TQR=0
        TQS=0
        f4
        n127.0.0.1:49735->127.0.0.1:47676
        TST=ESTABLISHED
        TQR=0
        TQS=0
        f5
        n127.0.0.1:47676->127.0.0.1:49735
        TST=ESTABLISHED
        TQR=0
        TQS=0
        f6
        n[::1]:49736->[::1]:47676
        TST=ESTABLISHED
        TQR=0
        TQS=0
        f7
        n[::1]:47676->[::1]:49736
        TST=ESTABLISHED
        TQR=0
        TQS=0

        LSOF;

    public function testTheListenerAndTheServerSideOfEachConnectionAreRead(): void
    {
        $sockets = LsofPortSocketTable::rows(self::CAPTURED, 47676, 501);

        self::assertCount(3, $sockets);
        self::assertTrue($sockets[0]->listening);
        self::assertSame(['*', 47676, 501], [$sockets[0]->localAddress, $sockets[0]->localPort, $sockets[0]->owner]);
        self::assertSame(['127.0.0.1', 47676, '127.0.0.1', 49735], [$sockets[1]->localAddress, $sockets[1]->localPort, $sockets[1]->remoteAddress, $sockets[1]->remotePort]);
        self::assertSame(['::1', '::1', 49736], [$sockets[2]->localAddress, $sockets[2]->remoteAddress, $sockets[2]->remotePort]);
    }

    public function testTheServerOfThisAccountServesBothConnections(): void
    {
        $table = new LsofPortSocketTable($this->readerAnswering(Result::successWithString(self::CAPTURED)), 501);

        self::assertTrue((new PortHolder($table))->serves(47676, 49735));
        self::assertTrue((new PortHolder($table))->serves(47676, 49736));
    }

    public function testAConnectionAnotherAccountAcceptedHasNoServerSideHereAndIsRefused(): void
    {
        // Only the client end is this account's, because macOS lists no other account's sockets.
        $clientOnly = "p8100\nf9\nn127.0.0.1:50100->127.0.0.1:7676\nTST=ESTABLISHED\n";
        $table = new LsofPortSocketTable($this->readerAnswering(Result::successWithString($clientOnly)), 501);

        self::assertFalse((new PortHolder($table))->serves(7676, 50100));
        self::assertNotNull((new PortHolder($table))->refusal('127.0.0.1', 7676, 50100));
    }

    public function testNoMatchingSocketIsAnEmptyTableAndAFailedReadIsNone(): void
    {
        self::assertSame([], (new LsofPortSocketTable($this->readerAnswering(Result::successWithString('')), 501))->onPort(7676));
        self::assertNull((new LsofPortSocketTable($this->readerAnswering(Result::commandFailure('lsof did not finish')), 501))->onPort(7676));
    }

    public function testOnlyThisAccountsUidIsTheServer(): void
    {
        $table = new LsofPortSocketTable($this->readerAnswering(Result::successWithString('')), 501);

        self::assertTrue($table->isServer(501));
        self::assertFalse($table->isServer(0));
        self::assertFalse($table->isServer(502));
    }

    public function testLsofIsAskedByItsPathForThisAccountAndPortAndANoMatchExitIsEmpty(): void
    {
        $reader = $this->readerAnswering(Result::successWithString(''));
        (new LsofPortSocketTable($reader, 501))->onPort(7676);

        self::assertSame(['/usr/sbin/lsof', '-nP', '-a', '-u', '501', '-iTCP:7676', '-F', 'pnT'], $reader->argv);
        self::assertSame([1], $reader->emptyExitCodes);
        self::assertNotNull($reader->limitSeconds);
    }

    public function testASocketWithoutItsStateOrOnAnotherPortIsLeftOut(): void
    {
        $text = "p1\nf3\nn127.0.0.1:7676->127.0.0.1:50000\nf4\nn*:7677\nTST=LISTEN\nf5\nn127.0.0.1:7676->127.0.0.1:50001\nTST=CLOSE_WAIT\n";

        self::assertSame([], LsofPortSocketTable::rows($text, 7676, 501));
    }

    /** @param Result<string> $answer */
    private function readerAnswering(Result $answer): RecordingReader
    {
        return new RecordingReader($answer);
    }
}

/** A reader that records what it was asked and answers as told. */
final class RecordingReader extends CommandOutputReader
{
    /** @var list<string> */
    public array $argv = [];

    /** @var list<int> */
    public array $emptyExitCodes = [];

    public ?float $limitSeconds = null;

    /** @param Result<string> $answer */
    public function __construct(private readonly Result $answer) {}

    public function read(CommandLine $command, array $emptyExitCodes = [], ?float $limitSeconds = null): Result
    {
        $this->argv = $command->argv();
        $this->emptyExitCodes = $emptyExitCodes;
        $this->limitSeconds = $limitSeconds;

        return $this->answer;
    }
}
