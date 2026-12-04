<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Windows php.ini that deploy\render-php-ini.ps1 renders loads every extension from a
 * program folder whose name has letters outside English, a `%NAME%`, or an emoji.
 *
 * The bundled PHP hands the ini's extension_dir to Windows in the PC's ANSI code page, so an
 * absolute path to such a folder names no file and the PHP starts with none of its
 * extensions, which stopped Setup with "could not prepare its settings". The test reaches the
 * bundled PHP through a junction with such a name, renders the ini for that path with the
 * shipped renderer, and asks the PHP which extensions it loaded. It needs Windows and the
 * FrankenPHP bundle in `~/.frankenphp`, and skips without either.
 */
final class WindowsIniLoadsInAnyFolderNameTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The extensions deploy\php.windows.ini loads, by the names PHP reports. */
    private const array EXTENSIONS = ['sqlite3', 'pdo_sqlite', 'curl', 'intl', 'mbstring', 'openssl', 'FFI', 'gd'];

    public function testEveryExtensionLoadsFromAFolderWithLettersOutsideEnglish(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The bundled Windows PHP runs only on Windows.');
        }
        $bundle = (string) getenv('USERPROFILE') . '\.frankenphp';
        if (!is_file($bundle . '\php.exe')) {
            self::markTestSkipped('The FrankenPHP bundle is not in ~/.frankenphp on this machine.');
        }

        $dir = $this->createTemporaryDirectory('ini-folder-name');
        $linked = $dir . '\Tabularr Médias Фильмы 東京 😀 100% %TEMP% a^b';

        try {
            file_put_contents($dir . '\probe.php', '<?php echo json_encode(get_loaded_extensions());');
            // A UTF-8 mark, because Windows PowerShell 5.1 reads a script without one in the
            // ANSI code page, and the paths come in through the environment for the same reason.
            file_put_contents($dir . '\render.ps1', "\u{FEFF}" . implode("\r\n", [
                '$ErrorActionPreference = "Stop"',
                // A junction rather than cmd.exe's mklink, which would expand the %TEMP% in the name.
                'New-Item -ItemType Junction -Path $env:PROBE_BUNDLE -Target $env:PROBE_TARGET | Out-Null',
                '. (Join-Path $env:PROBE_APP_ROOT "deploy\render-php-ini.ps1")',
                '$iniDir = Initialize-TabularrPhpIni -FrankenPhpExe (Join-Path $env:PROBE_BUNDLE "frankenphp.exe") -DataDir $env:PROBE_DATA -AppRoot $env:PROBE_APP_ROOT',
                '$env:PHPRC = $iniDir',
                '& (Join-Path $env:PROBE_BUNDLE "php.exe") (Join-Path $env:PROBE_DATA "..\probe.php")',
                '',
            ]));
            mkdir($dir . '\data');
            $render = new Process(
                ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $dir . '\render.ps1'],
                null,
                ['PROBE_APP_ROOT' => dirname(__DIR__, 3), 'PROBE_BUNDLE' => $linked, 'PROBE_TARGET' => $bundle, 'PROBE_DATA' => $dir . '\data', 'PHPRC' => false],
            );
            $render->setTimeout(120);
            $render->run();
            $output = $render->getOutput() . $render->getErrorOutput();
            self::assertSame(0, $render->getExitCode(), $output);

            preg_match('/\[[^\[\]]*\]\s*$/', $render->getOutput(), $json);
            $loaded = json_decode($json[0] ?? '[]', true);
            self::assertIsArray($loaded, $output);
            $names = array_map(static fn(mixed $name): string => is_string($name) ? $name : '', $loaded);
            self::assertSame([], array_values(array_diff(self::EXTENSIONS, $names)), 'Extensions the PHP did not load: ' . $output);
            self::assertStringNotContainsString('Unable to load dynamic library', $output);
        } finally {
            // rmdir removes the junction and leaves the bundle it points at.
            if (is_dir($linked)) {
                rmdir($linked);
            }
        }
    }
}
