<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\NativeFilePermissions;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The host's own permission calls, as far as any host can answer them.
 *
 * What a mode change does is the lab's to prove on Linux. These pin the answers that hold
 * everywhere: what is not there has no state, a folder that is there can be entered, and an
 * account with no name is its number.
 */
final class NativeFilePermissionsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testOnlyWindowsHasNoPermissions(): void
    {
        self::assertSame(PHP_OS_FAMILY !== 'Windows', (new NativeFilePermissions())->isSupported());
    }

    public function testAMissingPathHasNoState(): void
    {
        $missing = $this->createTemporaryDirectory('native-permissions') . '/absent';

        self::assertNull((new NativeFilePermissions())->stateOf($missing));
        self::assertFalse((new NativeFilePermissions())->canEnter($missing));
    }

    public function testAFolderThisProcessMadeCanBeEnteredAndHasAState(): void
    {
        $folder = $this->createTemporaryDirectory('native-permissions');
        $state = (new NativeFilePermissions())->stateOf($folder);

        self::assertTrue((new NativeFilePermissions())->canEnter($folder));
        self::assertNotNull($state);
        self::assertSame(0, $state->mode & ~07777, 'The mode carries no file-type bits.');
    }

    /** No account on any host is numbered this high, so the number is the name. */
    public function testAnUnknownAccountIsItsNumber(): void
    {
        self::assertSame('2147483000', (new NativeFilePermissions())->userName(2147483000));
        self::assertSame('2147483000', (new NativeFilePermissions())->groupName(2147483000));
    }
}
