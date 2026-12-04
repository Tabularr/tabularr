<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use App\Core\Diagnostics\WindowsProcessSource;

/**
 * A native process source that cannot answer, as on a PHP without FFI, so a test on a Windows
 * host reaches the PowerShell branch of {@see \App\Core\Diagnostics\WindowsProcessTable} it
 * drives, rather than the real processes kernel32 would list.
 */
final class NoNativeWindowsProcesses implements WindowsProcessSource
{
    public function phpProcesses(int $selfPid, string $binaryName): ?array
    {
        return null;
    }
}
