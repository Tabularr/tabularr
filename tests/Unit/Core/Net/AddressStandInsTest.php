<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\AddressStandIns;
use PHPUnit\Framework\TestCase;

/** One address has one stand-in within an export, however it is written. */
final class AddressStandInsTest extends TestCase
{
    public function testEachAddressKeepsItsNumber(): void
    {
        $standIns = new AddressStandIns();

        self::assertSame('[address 1]', $standIns->of('198.51.100.77'));
        self::assertSame('[address 2]', $standIns->of('2a02:1234::9a1'));
        self::assertSame('[address 1]', $standIns->of('198.51.100.77'));
        self::assertSame('[address 2]', $standIns->of('2A02:1234:0:0:0:0:0:9A1'));
        self::assertSame('[address 3]', $standIns->of('198.51.100.78'));
        self::assertSame('[address 1]', (new AddressStandIns())->of('198.51.100.78'));
    }
}
