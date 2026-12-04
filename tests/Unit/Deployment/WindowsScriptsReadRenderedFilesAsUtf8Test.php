<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * Every Windows script reads the Caddyfile and the rendered php.ini as UTF-8.
 *
 * Tabularr writes both as UTF-8 without a mark, and both name the program folder. Windows
 * PowerShell 5.1's `Get-Content` without `-Encoding` reads such a file in the PC's ANSI code
 * page, so a folder named "Tabularr Médias" reads back as "Tabularr MÃ©dias". The service
 * script then found that its web folder did not exist and refused to register the service, so
 * Setup did not finish in such a folder.
 */
final class WindowsScriptsReadRenderedFilesAsUtf8Test extends TestCase
{
    /** A `Get-Content` call whose line names the Caddyfile or the rendered php.ini. */
    private const string READ_OF_A_RENDERED_FILE = '/Get-Content\b[^\r\n]*(?:caddyfile|php\.ini|renderedIni)[^\r\n]*/i';

    public function testEveryReadOfTheCaddyfileOrTheRenderedIniNamesUtf8(): void
    {
        $root = dirname(__DIR__, 3);
        $reads = 0;
        $without = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/deploy', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || strtolower($file->getExtension()) !== 'ps1' || str_contains($file->getPathname(), 'build-cache')) {
                continue;
            }
            preg_match_all(self::READ_OF_A_RENDERED_FILE, (string) file_get_contents($file->getPathname()), $matches);
            foreach ($matches[0] as $line) {
                $reads++;
                if (!str_contains($line, '-Encoding UTF8')) {
                    $without[] = substr($file->getPathname(), strlen($root) + 1) . ': ' . trim($line);
                }
            }
        }

        self::assertGreaterThanOrEqual(5, $reads, 'The pattern no longer finds the reads it guards.');
        self::assertSame([], $without, 'These reads decode a UTF-8 file in the ANSI code page.');
    }
}
