<?php

declare(strict_types=1);

namespace Tests\Support\Files;

/**
 * Denies this account reads of a file for one test, through an ACL entry on Windows and mode 0000
 * elsewhere, and lifts every denial in {@see liftReadDenials()}, which the test's tearDown calls.
 */
trait DeniesReads
{
    /** @var list<WindowsReadDeny|string> Each denial, or the path whose mode was cleared. */
    private array $readDenials = [];

    /** @param string $windowsRights What {@see WindowsReadDeny::deny()} denies on Windows. */
    private function denyRead(string $path, string $windowsRights = 'R'): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $deny = WindowsReadDeny::deny($path, $windowsRights);
            self::assertInstanceOf(WindowsReadDeny::class, $deny, is_string($deny) ? $deny : '');
            $this->readDenials[] = $deny;
        } else {
            chmod($path, 0);
            $this->readDenials[] = $path;
        }
        clearstatcache(true, $path);
        if (@fopen($path, 'rb') !== false) {
            self::markTestSkipped('This account still reads ' . basename($path) . ' after the denial.');
        }
    }

    private function liftReadDenials(): void
    {
        foreach ($this->readDenials as $denial) {
            if ($denial instanceof WindowsReadDeny) {
                $denial->lift();
            } else {
                chmod($denial, 0644);
            }
        }
        $this->readDenials = [];
    }
}
