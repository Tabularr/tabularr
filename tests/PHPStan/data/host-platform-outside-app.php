<?php

declare(strict_types=1);

namespace Tests\Fixture\HostPlatform;

final class OutsideTheCheckedDirectories
{
    public function isWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows' || stripos(PHP_OS, 'WIN') === 0 || DIRECTORY_SEPARATOR === '\\';
    }
}
