<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\MacOsPortListenerTable;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\Runtime\FakeCommandOutputReader;

/**
 * The macOS table: `lsof -F pcn` rows captured on macOS 27 on 2026-11-10, then the wildcard
 * bind for a holder `lsof` cannot see.
 *
 * Runs on every host, because no development box here is a Mac. The bind is a stub, so these
 * tests never open a socket.
 */
final class MacOsPortListenerTableTest extends TestCase
{
    private const string OUTPUT = "p19604\ncfrankenphp\nf8\nn*:7676\nf9\nn127.0.0.1:7678\np20775\ncPython\nf3\nn[::1]:17995\nf4\nn10.0.0.5:51000\n";

    public function testNamesEveryListenerOnThePortWithItsOwner(): void
    {
        $listeners = $this->table()->parse(self::OUTPUT, 7676);

        self::assertCount(1, $listeners);
        self::assertSame('frankenphp (pid 19604)', $listeners[0]->program());
    }

    /** The second socket of a process keeps that process, and an IPv6 address keeps its brackets. */
    public function testEachSocketKeepsTheProcessThatOpenedIt(): void
    {
        self::assertSame('frankenphp (pid 19604)', $this->table()->parse(self::OUTPUT, 7678)[0]->program());
        self::assertSame('Python (pid 20775)', $this->table()->parse(self::OUTPUT, 17995)[0]->program());
        self::assertSame('127.0.0.1', $this->table()->parse(self::OUTPUT, 7678)[0]->address);
        self::assertSame('[::1]', $this->table()->parse(self::OUTPUT, 17995)[0]->address);
    }

    public function testAPortNobodyListensOnHasNoRows(): void
    {
        self::assertSame([], $this->table()->parse(self::OUTPUT, 7));
        self::assertSame([], $this->table()->parse('', 7676));
    }

    public function testAsksLsofForTheListenersOnThePortAndAcceptsItsNothingFound(): void
    {
        $reader = new FakeCommandOutputReader(['lsof' => Result::successWithString(self::OUTPUT)]);

        $result = (new MacOsPortListenerTable($reader, self::neverInUse(...), self::kernelUnreadable(...)))->listenersOn(7676);

        self::assertTrue($result->isSuccess());
        self::assertCount(1, $result->getValue());
        self::assertSame([['lsof', '-nP', '-iTCP:7676', '-sTCP:LISTEN', '-F', 'pcn']], $reader->commands);
        self::assertSame([[1]], $reader->emptyExitCodes);
    }

    /** A holder `lsof` cannot name still holds the port, and the bind is what finds it. */
    public function testAWildcardTheBindFindsTakenIsAnUnnamedHolder(): void
    {
        $reader = new FakeCommandOutputReader(['lsof' => Result::successWithString('')]);
        $asked = [];
        $inUse = static function (string $address, int $port) use (&$asked): bool {
            $asked[] = $address . ' ' . $port;

            return $address === '0.0.0.0';
        };

        $listeners = (new MacOsPortListenerTable($reader, $inUse, self::kernelUnreadable(...)))->listenersOn(7676)->getValue();

        self::assertSame(['0.0.0.0 7676', ':: 7676'], $asked);
        self::assertCount(1, $listeners);
        self::assertSame("a program this account cannot see, such as another user's", $listeners[0]->program());
    }

    public function testAPortLsofAndTheBindBothFindFreeIsFree(): void
    {
        $reader = new FakeCommandOutputReader(['lsof' => Result::successWithString('')]);

        self::assertSame([], (new MacOsPortListenerTable($reader, self::neverInUse(...), self::kernelUnreadable(...)))->listenersOn(7676)->getValue());
    }

    /** A holder `lsof` named is the answer, so the bind is never tried against a live server. */
    public function testANamedHolderSkipsTheBind(): void
    {
        $reader = new FakeCommandOutputReader(['lsof' => Result::successWithString(self::OUTPUT)]);
        $inUse = static function (): bool {
            self::fail('the bind ran although lsof named the holder');
        };

        self::assertCount(1, (new MacOsPortListenerTable($reader, $inUse, self::kernelUnreadable(...)))->listenersOn(7676)->getValue());
    }

    public function testAFailedReadIsAFailureAndNotAFreePort(): void
    {
        $reader = new FakeCommandOutputReader(['lsof' => Result::commandFailure('exited with status 2')]);

        self::assertTrue((new MacOsPortListenerTable($reader, self::neverInUse(...), self::kernelUnreadable(...)))->listenersOn(7676)->isFailure());
    }

    /**
     * A program of this account on the port is named from the kernel's own list, and no `lsof`
     * runs, because `lsof` waits in the kernel on a share whose server has gone silent.
     */
    public function testAHolderOfThisAccountIsNamedFromTheKernelWithoutLsof(): void
    {
        $reader = new FakeCommandOutputReader([]);
        $own = static fn(int $port): array => [['pid' => 73454, 'address' => '127.0.0.1', 'name' => 'Python']];
        $inUse = static function (): bool {
            self::fail('the bind ran although the kernel named the holder');
        };

        $listeners = (new MacOsPortListenerTable($reader, $inUse, $own))->listenersOn(7676)->getValue();

        self::assertCount(1, $listeners);
        self::assertSame('Python (pid 73454)', $listeners[0]->program());
        self::assertSame('127.0.0.1', $listeners[0]->address);
        self::assertSame(7676, $listeners[0]->port);
        self::assertSame([], $reader->commands, 'lsof ran beside the kernel read');
    }

    /** A port no program of this account holds goes to the bind, which finds another account's holder, and no `lsof` runs. */
    public function testAHolderTheKernelDoesNotListIsFoundByTheBindWithoutLsof(): void
    {
        $reader = new FakeCommandOutputReader([]);
        $none = static fn(int $port): array => [];

        $held = (new MacOsPortListenerTable($reader, static fn(string $address): bool => $address === '::', $none))->listenersOn(7676)->getValue();
        $free = (new MacOsPortListenerTable($reader, self::neverInUse(...), $none))->listenersOn(7676)->getValue();

        self::assertCount(1, $held);
        self::assertSame("a program this account cannot see, such as another user's", $held[0]->program());
        self::assertSame([], $free);
        self::assertSame([], $reader->commands, 'lsof ran beside the kernel read');
    }

    /** `lsof` is the table only where FFI cannot reach the kernel's list. */
    public function testLsofIsAskedOnlyWhereTheKernelCannotBeRead(): void
    {
        $reader = new FakeCommandOutputReader(['lsof' => Result::successWithString(self::OUTPUT)]);

        $listeners = (new MacOsPortListenerTable($reader, self::neverInUse(...), self::kernelUnreadable(...)))->listenersOn(7676)->getValue();

        self::assertSame('frankenphp (pid 19604)', $listeners[0]->program());
        self::assertSame([['lsof', '-nP', '-iTCP:7676', '-sTCP:LISTEN', '-F', 'pcn']], $reader->commands);
    }

    private static function neverInUse(): bool
    {
        return false;
    }

    /** No answer from the kernel, as where PHP has no FFI. */
    private static function kernelUnreadable(int $port): null
    {
        return null;
    }

    private function table(): MacOsPortListenerTable
    {
        return new MacOsPortListenerTable(new FakeCommandOutputReader([]), self::neverInUse(...));
    }
}
