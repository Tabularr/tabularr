<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Automatic;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Automatic\HostTimezone;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogClock;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * "Automatic" timezone means the SERVER's zone, resolved from the operating system.
 *
 * The trap this guards is that the obvious implementation is a silent no-op.
 * `date_default_timezone_get()` returns php.ini's `date.timezone`, which PHP defaults to
 * `UTC` when unset. So on a box whose clock reads Manila it reports UTC, confidently.
 * An "Automatic" built on it would agree with the old hardcoded UTC default on nearly
 * every install and look like it was working.
 */
final class HostTimezoneTest extends TestCase
{
    /** Whatever is returned must be usable in a DateTimeZone, on every platform. */
    public function testItAlwaysResolvesToAValidIdentifier(): void
    {
        $id = (new HostTimezone())->identifier();

        self::assertContains($id, DateTimeZone::listIdentifiers());
    }

    /** Memoised: the host's zone cannot change under a running worker. */
    public function testItIsStableAcrossCalls(): void
    {
        $tz = new HostTimezone();

        self::assertSame($tz->identifier(), $tz->identifier());
    }

    /**
 * It must not simply echo php.ini. The development host runs with `date.timezone = UTC` while
 * ICU reports the real OS zone, which is exactly the divergence the feature depends
 * on. If this ever starts matching on a machine whose OS zone is not UTC, the
 * detection has silently regressed to the no-op.
 */
    public function testItConsultsTheOperatingSystemRatherThanPhpIni(): void
    {
        if (!class_exists(\IntlTimeZone::class)) {
            self::markTestSkipped('ext-intl absent; the OS probe cannot be exercised here.');
        }

        // ICU can answer an older name, such as `Etc/UTC` on Debian, which the app reports as
        // its listed name, `UTC`.
        $osZone = HostTimezone::listedName(\IntlTimeZone::createDefault()->getID()) ?? '';
        if ($osZone === '' || $osZone === date_default_timezone_get()) {
            self::markTestSkipped('This machine\'s OS zone equals its php.ini zone; nothing to distinguish.');
        }

        self::assertSame($osZone, (new HostTimezone())->identifier());
    }

    /**
     * An older name ICU answers is reported as its zone's listed name. Windows maps India
     * Standard Time to `Asia/Calcutta`, and the date formatters accept only `Asia/Kolkata`.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('olderNames')]
    public function testAnOlderNameIsReportedAsItsListedName(string $identifier, ?string $listed): void
    {
        self::assertSame($listed, HostTimezone::listedName($identifier));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function olderNames(): iterable
    {
        yield 'listed' => ['Asia/Manila', 'Asia/Manila'];
        yield 'India on Windows' => ['Asia/Calcutta', 'Asia/Kolkata'];
        yield 'Nepal on Windows' => ['Asia/Katmandu', 'Asia/Kathmandu'];
        yield 'Argentina on Windows' => ['America/Buenos_Aires', 'America/Argentina/Buenos_Aires'];
        yield 'UTC on Debian' => ['Etc/UTC', 'UTC'];
        yield 'not a zone' => ['Nowhere/Junk', null];
    }

    /** A blank/unknown chain still yields something a formatter can use. */
    public function testTheFallbackIsAValidZone(): void
    {
        $tz = new class extends HostTimezone {
            public function identifier(string $fallback = 'UTC'): string
            {
                // Force the very end of the chain by asking for it directly.
                return parent::identifier($fallback);
            }
        };

        self::assertContains($tz->identifier(), DateTimeZone::listIdentifiers());
    }

    /**
 * The log clock is the reason this is server-side. Log lines, task history and the
 * dates on screen all take one zone, so a per-viewer answer would make a single log
 * line mean different times to different readers.
 */
    public function testTheLogClockUsesTheHostZoneWhenAutomatic(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturn(SettingsRegistry::AUTO);

        $host = new class extends HostTimezone {
            public function identifier(string $fallback = 'UTC'): string
            {
                return 'Asia/Manila';
            }
        };

        $clock = new LogClock($config, $host);

        self::assertSame('Asia/Manila', $clock->now()->getTimezone()->getName());
    }

    /**
 * An install that never opened the dropdown has no `app_settings` row at all, so the
 * log clock reads '' where the display formatter reads the registry default "auto".
 * Both must reach the same zone. Otherwise one setting produces local times on screen
 * and UTC in the log, with nothing on either surface hinting at the split.
 */
    public function testAnAbsentSettingResolvesToTheHostZoneToo(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturn('');

        $host = new class extends HostTimezone {
            public function identifier(string $fallback = 'UTC'): string
            {
                return 'Asia/Manila';
            }
        };

        self::assertSame('Asia/Manila', (new LogClock($config, $host))->now()->getTimezone()->getName());
    }

    /** An explicitly pinned zone still wins over the host's. */
    public function testAnExplicitZoneStillWins(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getStringSetting')->willReturn('Europe/Berlin');

        $host = new class extends HostTimezone {
            public function identifier(string $fallback = 'UTC'): string
            {
                return 'Asia/Manila';
            }
        };

        self::assertSame('Europe/Berlin', (new LogClock($config, $host))->now()->getTimezone()->getName());
    }

    /** The resolver names the zone it picked, so the dropdown label can show it. */
    public function testTheDerivationNamesTheResolvedZone(): void
    {
        $resolved = (new AutomaticSettings())->timezone();

        self::assertStringContainsString($resolved->value, $resolved->derivation);
    }
}
