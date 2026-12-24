<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Platform\HostPlatform;
use App\Core\Process\ProcessPlace;
use PHPUnit\Framework\TestCase;

/** Two processes read one process table only in the same place, so a pid recorded in one says nothing in another. */
final class ProcessPlaceTest extends TestCase
{
    public function testAContainerAndARebootAreOtherPlacesOnLinux(): void
    {
        $here = self::linux('boot-1', 'pid:[4026531836]');

        self::assertSame($here, self::linux('boot-1', 'pid:[4026531836]'));
        self::assertNotSame($here, self::linux('boot-1', 'pid:[4026532456]'), 'another container with the same hostname');
        self::assertNotSame($here, self::linux('boot-2', 'pid:[4026531836]'), 'another computer with the same hostname, or this one after a restart');
    }

    public function testAPlaceThatCannotBeReadIsNone(): void
    {
        self::assertNull(self::linux('', 'pid:[4026531836]'));
        self::assertNull(self::linux('boot-1', ''));
    }

    public function testElsewhereThePlaceIsTheComputer(): void
    {
        self::assertSame(php_uname('n'), ProcessPlace::current(HostPlatform::Windows));
        self::assertSame(php_uname('n'), ProcessPlace::current(HostPlatform::MacOs));
        self::assertNull(ProcessPlace::current(HostPlatform::Other));
        self::assertNotNull(ProcessPlace::current());
    }

    private static function linux(string $boot, string $namespace): ?string
    {
        return ProcessPlace::current(HostPlatform::Linux, static fn(): string => $boot . "\n", static fn(): string => $namespace);
    }
}
