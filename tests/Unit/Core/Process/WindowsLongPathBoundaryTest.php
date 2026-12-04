<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\WindowsLongPath;
use PHPUnit\Framework\TestCase;

final class WindowsLongPathBoundaryTest extends TestCase
{
    public function testAnEmbeddedDrivePrefixDoesNotMakeAStreamOrRelativeNameAbsolute(): void
    {
        foreach (['concat:D:/media/', 'relative/C:/media/', 'https://example.test/C:/media/'] as $prefix) {
            $path = $prefix . str_repeat('x', 280) . '.mkv';

            self::assertSame($path, WindowsLongPath::forToolArgument($path, true));
        }
    }
}
