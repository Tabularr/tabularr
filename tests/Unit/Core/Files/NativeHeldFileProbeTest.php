<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\NativeHeldFileProbe;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\WindowsFileHold;
use Tests\Support\Files\WindowsReadDeny;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The warning text decides on every host, and the Windows cases hold and deny a real file,
 * asserting first that the hold or the deny bit, so a refusal the test never caused cannot
 * pass for one it did.
 */
final class NativeHeldFileProbeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** PHP 8.5's warnings for a failed `fopen()` on Windows, as measured on 2026-10-25. */
    #[DataProvider('openWarnings')]
    public function testOnlyTheSharingViolationWarningNamesAHeldFile(string $warning, bool $held): void
    {
        self::assertSame($held, NativeHeldFileProbe::namesASharingViolation($warning));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function openWarnings(): iterable
    {
        $prefix = 'fopen(C:\media\Movies\Title (2020)\Title (2020).mkv): Failed to open stream: ';
        yield 'sharing violation' => [$prefix . 'Resource temporarily unavailable', true];
        yield 'access denied' => [$prefix . 'Permission denied', false];
        yield 'missing' => [$prefix . 'No such file or directory', false];
        yield 'no warning' => ['', false];
    }

    /** A POSIX host never opens the file, because no lock there refuses an open. */
    public function testAPosixHostAnswersFreeWithoutOpeningTheFile(): void
    {
        $path = $this->createTemporaryFile('held-probe', 'movie.mkv');
        file_put_contents($path, 'media');
        $hold = PHP_OS_FAMILY === 'Windows' ? $this->hold($path, 0) : null;

        self::assertFalse((new NativeHeldFileProbe(HostPlatform::Linux))->isHeldWithoutReadSharing($path));
        self::assertFalse((new NativeHeldFileProbe(HostPlatform::MacOs))->isHeldWithoutReadSharing($path));
        $hold?->release();
    }

    /**
     * A file held with share mode 0 is held, and it is free again once the holder closes it.
     * A writer that shares reads, a denied file and a missing file are not held.
     */
    public function testOnWindowsOnlyAHolderThatRefusesReadsMakesAFileHeld(): void
    {
        $this->requireWindows();
        $probe = new NativeHeldFileProbe(HostPlatform::Windows);
        $held = $this->createTemporaryFile('held-probe', 'held.mkv');
        $shared = $this->createTemporaryFile('held-probe', 'shared.mkv');
        $denied = $this->createTemporaryFile('held-probe', 'denied.mkv');
        foreach ([$held, $shared, $denied] as $path) {
            file_put_contents($path, 'media');
        }

        $exclusive = $this->hold($held, 0);
        $sharing = $this->hold($shared, WindowsFileHold::SHARE_READ);
        $deny = WindowsReadDeny::deny($denied);
        self::assertInstanceOf(WindowsReadDeny::class, $deny, is_string($deny) ? $deny : '');
        self::assertFalse(@fopen($denied, 'rb'), 'The deny did not refuse this account a read.');

        self::assertSame(
            ['held' => true, 'shared' => false, 'denied' => false, 'missing' => false],
            [
                'held' => $probe->isHeldWithoutReadSharing($held),
                'shared' => $probe->isHeldWithoutReadSharing($shared),
                'denied' => $probe->isHeldWithoutReadSharing($denied),
                'missing' => $probe->isHeldWithoutReadSharing(dirname($held) . '/missing.mkv'),
            ],
        );

        $exclusive->release();
        $sharing->release();
        $deny->lift();
        self::assertFalse($probe->isHeldWithoutReadSharing($held), 'A closed hold leaves the file free.');
    }

    /** The open is a plain read, so the probe leaves the holder's handle and the file intact. */
    public function testOnWindowsAFreeFileIsClosedAgainAfterTheProbe(): void
    {
        $this->requireWindows();
        $path = $this->createTemporaryFile('held-probe', 'free.mkv');
        file_put_contents($path, 'media');

        self::assertFalse((new NativeHeldFileProbe(HostPlatform::Windows))->isHeldWithoutReadSharing($path));
        self::assertTrue($this->hold($path, 0)->isHeld(), 'The probe left its own handle open.');
    }

    private function requireWindows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Only Windows refuses an open for another program\'s share mode.');
        }
    }

    private function hold(string $path, int $shareMode): WindowsFileHold
    {
        $hold = WindowsFileHold::open($path, $shareMode);
        if ($hold === null) {
            self::markTestSkipped('FFI cannot reach kernel32 in this PHP.');
        }
        self::assertTrue($hold->isHeld(), 'The test could not open ' . $path . ' to hold it.');

        return $hold;
    }
}
