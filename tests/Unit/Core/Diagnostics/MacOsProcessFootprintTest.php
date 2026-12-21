<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\MacOsProcessFootprint;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/** The physical footprint of a process, which only macOS has. */
final class MacOsProcessFootprintTest extends TestCase
{
    public function testEveryOtherSystemHasNone(): void
    {
        foreach ([HostPlatform::Linux, HostPlatform::Windows, HostPlatform::Other] as $platform) {
            self::assertNull((new MacOsProcessFootprint($platform))->bytes((int) getmypid()), $platform->name);
        }
    }

    /** A library that will not bind leaves the footprint unknown and raises nothing. */
    public function testALibraryThatWillNotBindLeavesItUnknown(): void
    {
        $footprint = new MacOsProcessFootprint(HostPlatform::MacOs, __DIR__ . '/no-such-library.dylib');

        self::assertNull($footprint->bytes((int) getmypid()));
        self::assertNull($footprint->bytes((int) getmypid()), 'The second question is answered the same way.');
    }

    #[RequiresOperatingSystemFamily('Darwin')]
    #[RequiresPhpExtension('ffi')]
    public function testAMacGivesThisProcessAndRefusesAnotherAccounts(): void
    {
        $footprint = new MacOsProcessFootprint();
        $own = $footprint->bytes((int) getmypid());

        self::assertNotNull($own);
        self::assertGreaterThan(memory_get_usage(), $own + 64 * 1048576);
        if (posix_geteuid() !== 0) {
            self::assertNull($footprint->bytes(1), 'launchd belongs to root.');
        }
    }
}
