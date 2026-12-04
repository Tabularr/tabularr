<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\MacOsPortListenerTable;
use App\Core\Diagnostics\PortListenerTableFactory;
use App\Core\Diagnostics\PosixPortListenerTable;
use App\Core\Diagnostics\WindowsPortListenerTable;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The OS dispatch, asserted in BOTH directions on either kind of box.
 *
 * `bin/check-port.php` is the one caller, and it runs before the app can start. On a
 * conflict it is the only thing that says which process holds the port. The two tables
 * parse output the other host cannot produce (`netstat -ano` against `ss -lntp`), so a
 * factory that picked the wrong one would come back with "nothing is listening" on a
 * port that plainly is, and the branch this machine takes is the one that would still
 * look right. Reading `PHP_OS_FAMILY` inline made the swap unobservable on every
 * machine at once; {@see PortListenerTableFactory::forHost()} takes the answer instead.
 */
final class PortListenerTableFactoryTest extends TestCase
{
    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function hostFamilies(): iterable
    {
        yield 'Windows reads netstat' => ['Windows', WindowsPortListenerTable::class];
        yield 'Linux reads ss' => ['Linux', PosixPortListenerTable::class];
        yield 'macOS reads lsof' => ['Darwin', MacOsPortListenerTable::class];
        yield 'BSD reads ss' => ['BSD', PosixPortListenerTable::class];
        yield 'an unrecognized family falls to POSIX' => ['Solaris', PosixPortListenerTable::class];
    }

    /** @param class-string $expected */
    #[DataProvider('hostFamilies')]
    public function testTheFamilyDecidesWhichTableIsBuilt(string $osFamily, string $expected): void
    {
        self::assertInstanceOf($expected, (new PortListenerTableFactory())->forHost(HostPlatform::fromFamily($osFamily)));
    }

    /**
     * And the un-parameterized entry point still asks about THIS host. A `forThisHost()`
     * that passed a constant would satisfy every case above while shipping one table to
     * every machine.
     */
    public function testForThisHostAsksAboutTheRunningHost(): void
    {
        $factory = new PortListenerTableFactory();

        self::assertSame(
            $factory->forHost(HostPlatform::fromFamily(PHP_OS_FAMILY))::class,
            $factory->forThisHost()::class,
        );
    }
}
