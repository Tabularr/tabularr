<?php

declare(strict_types=1);

namespace Tests\Support\Temp;

/**
 * The message a test fails with when its temporary directory is still on disk.
 *
 * It is pure, taking surviving paths in and handing text out, so the wording is asserted
 * without leaking a directory to produce one. {@see \Tests\Support\DataRoot\StrayDataRootReport}
 * splits its decision from its reporting the same way.
 */
final class LeakedTemporaryDirectoryReport
{
    /** @param list<string> $survivors paths still on disk, deepest first */
    public static function message(array $survivors): string
    {
        $lines = [
            '',
            'LEAKED TEMPORARY DIRECTORY — this test left ' . count($survivors) . ' path(s) on disk:',
            '',
        ];
        foreach ($survivors as $path) {
            $lines[] = '    ' . $path;
        }

        return implode(PHP_EOL, array_merge($lines, [
            '',
            '  The removal is recursive and collects reference cycles before it gives up, so a',
            '  survivor means something still holds the file open. On Windows an open handle',
            '  refuses the unlink and the directory that holds it cannot be removed.',
            '',
            '  A database file above is the usual cause. Close the connection in tearDown(),',
            '  which runs before this check:',
            '',
            '      $this->mainDatabase?->close();',
            '',
            '  Do not delete the file by hand in tearDown(). A cleanup keyed to filenames is',
            '  what this helper replaces, and the next sidecar SQLite writes escapes it again.',
            '',
        ])) . PHP_EOL;
    }
}
