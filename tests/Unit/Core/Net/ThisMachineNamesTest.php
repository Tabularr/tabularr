<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Core\Net\ThisMachineNames;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/** The names and addresses a browser on this computer uses for it. */
final class ThisMachineNamesTest extends TestCase
{
    public function testLoopbackNamesNeedNoReading(): void
    {
        $reads = 0;
        $names = new ThisMachineNames(new SettableMonotonicClock(), static function () use (&$reads): array {
            $reads++;

            return [];
        });

        foreach (['localhost', 'LOCALHOST.', 'app.localhost', '127.0.0.1', '127.0.1.1', '[::1]', '::1'] as $host) {
            self::assertTrue($names->names($host), $host);
        }
        self::assertSame(0, $reads);
    }

    public function testNamesCompareInOneSpelling(): void
    {
        $names = new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => ['Host.Lab.', 'FE80::1', '192.168.1.56']);

        self::assertTrue($names->names('host.lab'));
        self::assertTrue($names->names('HOST.LAB.'));
        self::assertTrue($names->names('[fe80::1]'));
        self::assertTrue($names->names('::ffff:192.168.1.56'));
        self::assertFalse($names->names('host'));
        self::assertFalse($names->names(''));
        self::assertFalse($names->names('example.com'));
    }

    public function testTheNamesAreReadAgainAfterAMinute(): void
    {
        $clock = new SettableMonotonicClock();
        $answers = [['old.lab'], ['new.lab']];
        $names = new ThisMachineNames($clock, static function () use (&$answers): array {
            return array_shift($answers) ?? [];
        });

        self::assertTrue($names->names('old.lab'));
        $clock->advance(59.0);
        self::assertTrue($names->names('old.lab'));
        $clock->advance(1.0);
        self::assertFalse($names->names('old.lab'));
        self::assertTrue($names->names('new.lab'));
    }

    /**
     * The real reading that needs no lookup holds this computer's host name, its .local name and its
     * loopback address.
     */
    public function testReadingThisComputerFindsItsOwnNames(): void
    {
        $read = ThisMachineNames::readLocal();
        $hostName = gethostname();
        self::assertNotFalse($hostName);
        $short = strtolower(explode('.', $hostName, 2)[0]);

        self::assertContains(strtolower(rtrim($hostName, '.')), $read);
        self::assertContains($short . '.local', $read);
        self::assertContains('127.0.0.1', $read);
        self::assertSame($read, array_values(array_unique($read)));
    }
}
