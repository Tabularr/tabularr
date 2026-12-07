<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Automatic;

use App\Config\Automatic\HostTimezone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\HostTimezoneSources;

/** Verifies source precedence, validation and memoization without host timezone assumptions. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HostTimezoneFallbackTest extends TestCase
{
    protected function setUp(): void
    {
        require dirname(__DIR__, 3) . '/Support/Config/HostTimezoneSources.php';
    }

    /** @return iterable<string, array{string|false, bool, string|false, string, string}> */
    public static function sources(): iterable
    {
        yield 'timezone file wins' => [" Asia/Manila\n", true, '/usr/share/zoneinfo/Europe/Berlin', 'UTC', 'Asia/Manila'];
        yield 'invalid file falls through' => ['invalid/zone', true, '/usr/share/zoneinfo/Europe/Berlin', 'UTC', 'Europe/Berlin'];
        yield 'blank file falls through' => [" \n", true, '/usr/share/zoneinfo/Europe/Berlin', 'UTC', 'Europe/Berlin'];
        yield 'missing file falls through' => [false, true, '/usr/share/zoneinfo/Asia/Manila', 'UTC', 'Asia/Manila'];
        yield 'broken link falls through' => [false, true, false, ' Europe/Berlin ', 'Europe/Berlin'];
        yield 'foreign target falls through' => [false, true, '/unrelated/Asia/Manila', ' Europe/Berlin ', 'Europe/Berlin'];
        yield 'invalid link falls through' => [false, true, '/usr/share/zoneinfo/invalid/zone', ' Europe/Berlin ', 'Europe/Berlin'];
        yield 'no link uses ini' => [false, false, false, ' Europe/Berlin ', 'Europe/Berlin'];
        yield 'all sources absent' => [false, false, false, '', 'Pacific/Auckland'];
        yield 'all sources invalid' => ['invalid/zone', true, '/usr/share/zoneinfo/invalid/zone', 'invalid/zone', 'Pacific/Auckland'];
    }

    #[DataProvider('sources')]
    public function testTheFirstUsableCandidateWins(
        string|false $timezone,
        bool $linked,
        string|false $target,
        string $ini,
        string $expected,
    ): void {
        HostTimezoneSources::$timezone = $timezone;
        HostTimezoneSources::$linked = $linked;
        HostTimezoneSources::$target = $target;
        HostTimezoneSources::$ini = $ini;

        self::assertSame($expected, (new HostTimezone())->identifier('Pacific/Auckland'));
    }

    public function testTheFirstResolutionIsRetainedWhenSourcesChange(): void
    {
        HostTimezoneSources::$timezone = 'Asia/Manila';
        $resolver = new HostTimezone();
        self::assertSame('Asia/Manila', $resolver->identifier());
        HostTimezoneSources::$timezone = 'Europe/Berlin';
        // @phpstan-ignore staticMethod.alreadyNarrowedType (the test proves the first answer is kept after the sources change, which PHPStan does not see the resolver read)
        self::assertSame('Asia/Manila', $resolver->identifier());
    }

    public function testANonSymlinkDoesNotReadALinkTarget(): void
    {
        HostTimezoneSources::$ini = 'UTC';
        self::assertSame('UTC', (new HostTimezone())->identifier());
        self::assertSame(0, HostTimezoneSources::$targetReads);
    }
}
