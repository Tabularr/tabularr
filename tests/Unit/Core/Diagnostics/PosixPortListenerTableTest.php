<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\PosixPortListenerTable;
use App\Core\Diagnostics\ProcessImagePath;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\ExecutableSearch;
use PHPUnit\Framework\TestCase;
use Tests\Support\Runtime\FakeCommandOutputReader;

/**
 * The `ss -Hltnp` parser.
 *
 * Runs on every host, including a Windows development host that has no `ss` at all, which is the
 * point. Production is Linux, and a parser that only executes on the machine nobody deploys
 * to is a parser nothing checks.
 */
final class PosixPortListenerTableTest extends TestCase
{
    public function testLeadingWhitespaceDoesNotHideAListener(): void
    {
        $reader = new FakeCommandOutputReader([]);
        $listeners = $this->table($reader)->parse("  LISTEN 0 4096 127.0.0.1:7676 *:*\n", 7676);

        self::assertCount(1, $listeners);
        self::assertSame('127.0.0.1', $listeners[0]->address);
    }

    /** `ss -Hltnp` as it comes back on Debian, with the owning user visible (root). */
    private const string PRIVILEGED_OUTPUT = <<<'TXT'
    LISTEN 0      4096         0.0.0.0:7676       0.0.0.0:*    users:(("frankenphp",pid=812,fd=9))
    LISTEN 0      4096       127.0.0.1:2019       0.0.0.0:*    users:(("frankenphp",pid=812,fd=7))
    LISTEN 0      128          0.0.0.0:22         0.0.0.0:*    users:(("sshd",pid=655,fd=3))
    TXT;

    /** A table that asks this computer about no process, because a fixture's pid can be a real one here. */
    private function table(FakeCommandOutputReader $reader): PosixPortListenerTable
    {
        return new PosixPortListenerTable($reader, new ProcessImagePath(HostPlatform::MacOs));
    }

    /** The pid of this very process stands for a fixture's pid that a real process holds. */
    public function testAFixturesPidIsNeverLookedUpOnTheComputerThatRunsTheTests(): void
    {
        $pid = getmypid();
        $listeners = $this->table(new FakeCommandOutputReader([]))->parse("LISTEN 0 5 0.0.0.0:7676 0.0.0.0:* users:((\"fixture\",pid={$pid},fd=3))", 7676);

        self::assertSame("fixture (pid {$pid})", $listeners[0]->program());
    }

    public function testFindsTheListenerWithItsOwner(): void
    {
        $listeners = $this->table(new FakeCommandOutputReader([]))->parse(self::PRIVILEGED_OUTPUT, 7676);

        self::assertCount(1, $listeners);
        self::assertSame('0.0.0.0', $listeners[0]->address);
        self::assertSame(812, $listeners[0]->pid);
        self::assertSame('frankenphp', $listeners[0]->processName);
        self::assertSame('frankenphp (pid 812)', $listeners[0]->program());
    }

    /** A socket children inherited names every holder, and `ss` lists the newest first. */
    public function testEveryProcessHoldingAnInheritedSocketIsAListener(): void
    {
        $output = 'LISTEN 0 32 127.0.0.1:33645 0.0.0.0:* users:(("ss",pid=54334,fd=4),("sh",pid=54333,fd=4),("php",pid=54330,fd=4))';

        $listeners = $this->table(new FakeCommandOutputReader([]))->parse($output, 33645);

        self::assertSame(
            ['ss' => 54334, 'sh' => 54333, 'php' => 54330],
            array_combine(
                array_map(static fn($listener): string => $listener->processName, $listeners),
                array_map(static fn($listener): int => $listener->pid, $listeners),
            ),
        );
    }

    /** A program names itself, with a space, a quote, or what a terminal would act on. */
    public function testAProgramIsNamedWhateverItsNameHolds(): void
    {
        $names = [];
        foreach (['Plex Media Serv', 'a"b(c', "x\x1b[31mred\u{9b}m", 'café'] as $name) {
            $row = "LISTEN 0 5 0.0.0.0:7676 0.0.0.0:* users:((\"{$name}\",pid=812,fd=3),(\"php\",pid=813,fd=3))";
            foreach ($this->table(new FakeCommandOutputReader([]))->parse($row, 7676) as $listener) {
                $names[] = "{$listener->processName} {$listener->pid}";
            }
        }

        self::assertSame(
            ['Plex Media Serv 812', 'php 813', 'a"b(c 812', 'php 813', 'x[31mredm 812', 'php 813', 'café 812', 'php 813'],
            $names,
        );
    }

    public function testReportsNothingForAFreePort(): void
    {
        self::assertSame([], $this->table(new FakeCommandOutputReader([]))->parse(self::PRIVILEGED_OUTPUT, 8080));
    }

    /**
     *  Without privilege `ss` omits the `users:(…)` column entirely.
     *
     * The socket is still a real conflict; it just has no name on it. Dropping such rows
     * would make an unprivileged check report every port free. And the app's own service
     * user is exactly the account that cannot see another user's sockets.
     */
    public function testStillFindsAListenerWhenTheOwnerIsNotVisible(): void
    {
        $output = "LISTEN 0      4096         0.0.0.0:7676       0.0.0.0:*\n";

        $listeners = $this->table(new FakeCommandOutputReader([]))->parse($output, 7676);

        self::assertCount(1, $listeners);
        self::assertSame(0, $listeners[0]->pid);
        self::assertSame(
            "a program this account cannot see, such as another user's",
            $listeners[0]->program(),
            'A holder of another account is named as one, never as a Windows system reservation.',
        );
    }

    public function testParsesIpv6AndWildcardAddresses(): void
    {
        $output = <<<'TXT'
        LISTEN 0      4096            [::]:7676          [::]:*    users:(("frankenphp",pid=812,fd=11))
        LISTEN 0      4096           [::1]:7676          [::]:*    users:(("other",pid=99,fd=4))
        LISTEN 0      4096               *:7676             *:*    users:(("java",pid=77,fd=5))
        TXT;

        $listeners = $this->table(new FakeCommandOutputReader([]))->parse($output, 7676);

        self::assertSame(
            ['[::]', '[::1]', '*'],
            array_map(static fn($listener): string => $listener->address, $listeners),
        );
    }

    /** A non-LISTEN row on the same port is not in anyone's way. */
    public function testIgnoresEstablishedSockets(): void
    {
        $output = "ESTAB  0      0            10.0.0.5:7676      10.0.0.9:51234 users:((\"frankenphp\",pid=812,fd=20))\n";

        self::assertSame([], $this->table(new FakeCommandOutputReader([]))->parse($output, 7676));
    }

    /**
     * A non-LISTEN row does not end the scan.
     *
     * `ss -Hltn` is asked for listeners only, but the app also parses captured output
     * from elsewhere, and a machine busy enough to have a port conflict is one whose
     * table has other rows in it. Stopping at the first row that is not a listener
     * reports every port free. The one wrong answer this check must never give.
     */
    public function testANonListenRowDoesNotEndTheScan(): void
    {
        $output = "ESTAB  0      0            10.0.0.5:22        10.0.0.9:51234\n"
            . "LISTEN 0      4096         0.0.0.0:7676       0.0.0.0:*      users:((\"frankenphp\",pid=812,fd=9))\n";

        $listeners = $this->table(new FakeCommandOutputReader([]))->parse($output, 7676);

        self::assertCount(1, $listeners);
        self::assertSame(812, $listeners[0]->pid);
    }

    /**
     * An address column that is only a port is not an address. The same claim the
     * Windows parser makes, because the same `strrpos` split is behind both and half a
     * split result is worse than none: it reports a clash at "" that nobody can find.
     */
    public function testAnAddressColumnWithNoAddressIsNotAListener(): void
    {
        $output = "LISTEN 0      4096         :7676              0.0.0.0:*\n";

        self::assertSame([], $this->table(new FakeCommandOutputReader([]))->parse($output, 7676));
    }

    public function testDoesNotMatchAPortByPrefix(): void
    {
        self::assertSame([], $this->table(new FakeCommandOutputReader([]))->parse(self::PRIVILEGED_OUTPUT, 767));
    }

    public function testReadsThroughToTheCommand(): void
    {
        $reader = new FakeCommandOutputReader(['ss' => Result::successWithString(self::PRIVILEGED_OUTPUT)]);

        $result = $this->table($reader)->listenersOn(2019);

        self::assertTrue($result->isSuccess());
        self::assertCount(1, $result->getValue());
        self::assertSame('127.0.0.1', $result->getValue()[0]->address);
    }

    /** A missing `ss` is a failure to report, never an implied "the port is free". */
    public function testAFailedReadIsAFailureNotAFreePort(): void
    {
        $reader = new FakeCommandOutputReader(['ss' => Result::commandFailure('Could not start "ss".')]);

        $result = $this->table($reader)->listenersOn(7676);

        self::assertTrue($result->isFailure());
        self::assertSame(
            (new ExecutableSearch())->whyNotExecutable('ss') !== null
                ? 'ss is not installed'
                : 'Could not read the TCP listener table: Could not start "ss".',
            $result->getMessage(),
        );
    }
}
