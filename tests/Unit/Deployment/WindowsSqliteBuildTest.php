<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The Windows installer ships a libsqlite3.dll built from the pinned amalgamation without
 * `/Qspectre`, and this holds the manifest, the flag set and the installer wiring to that.
 *
 * A build that drifts back to the bundle's DLL still installs and runs, about 1.45 times slower
 * on every query, so nothing but this test and verify-install.ps1 reports it. See
 * deploy/windows/README.md, "The bundled SQLite library".
 */
final class WindowsSqliteBuildTest extends TestCase
{
    private const string MANIFEST = 'deploy/windows/sqlite/libsqlite3.json';
    private const string BUILD_SCRIPT = 'deploy/windows/sqlite/build-sqlite.ps1';
    private const string INSTALLER = 'deploy/windows/installer/build-installer.ps1';

    /** The winlibs release compile flags minus `/Qspectre`. */
    private const array COMPILE_FLAGS = ['/Zi', '/MD', '/guard:cf', '/Zc:inline', '/Ox', '/W3', '/GF', '/GL', '/Gw'];

    private const array LINK_FLAGS = ['/GUARD:CF', '/INCREMENTAL:NO', '/NXCOMPAT', '/DYNAMICBASE', '/LTCG'];

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path, "$relative has moved; this gate is now checking nothing.");

        return (string) file_get_contents($path);
    }

    /** @return array<string, mixed> */
    private function manifest(): array
    {
        $decoded = json_decode($this->read(self::MANIFEST), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function testTheManifestPinsOneReleaseBySqliteOrgUrlAndSha3(): void
    {
        $manifest = $this->manifest();

        self::assertIsString($manifest['version'] ?? null);
        self::assertMatchesRegularExpression('/^(\d+)\.(\d+)\.(\d+)$/', $manifest['version']);
        [$major, $minor, $patch] = array_map('intval', explode('.', $manifest['version']));
        $number = sprintf('%d%02d%02d00', $major, $minor, $patch);

        self::assertIsString($manifest['url'] ?? null);
        self::assertMatchesRegularExpression(
            '#^https://sqlite\.org/\d{4}/sqlite-amalgamation-' . $number . '\.zip$#',
            $manifest['url'],
            'The amalgamation URL must be the sqlite.org one for the pinned version, or the swap '
            . 'changes the SQLite version as well as the build flags.',
        );
        self::assertIsString($manifest['sha3_256'] ?? null);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $manifest['sha3_256']);
        self::assertIsString($manifest['source_id'] ?? null);
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} [0-9a-f]{64}$/',
            $manifest['source_id'],
        );
    }

    public function testTheFlagSetIsTheWinlibsReleaseSetWithoutQspectre(): void
    {
        $manifest = $this->manifest();

        self::assertIsArray($manifest['compile_flags'] ?? null);
        self::assertContains('/guard:cf', $manifest['compile_flags']);
        foreach ($manifest['compile_flags'] as $flag) {
            self::assertIsString($flag);
            self::assertStringStartsNotWith(
                '/qspectre',
                strtolower($flag),
                'A /Qspectre flag puts back the lfence instructions this build exists to remove.',
            );
        }
        self::assertSame(self::COMPILE_FLAGS, $manifest['compile_flags']);
        self::assertSame(self::LINK_FLAGS, $manifest['link_flags'] ?? null);

        self::assertIsArray($manifest['defines'] ?? null);
        foreach ([
            'SQLITE_THREADSAFE=1',
            'SQLITE_ENABLE_FTS3=1',
            'SQLITE_ENABLE_FTS4=1',
            'SQLITE_ENABLE_FTS5=1',
            'SQLITE_ENABLE_JSON1=1',
            'SQLITE_ENABLE_COLUMN_METADATA=1',
            'SQLITE_CORE=1',
            'SQLITE_API=__declspec(dllexport)',
        ] as $define) {
            self::assertContains($define, $manifest['defines']);
        }
    }

    public function testTheBuildScriptRefusesWhatThePlanRefuses(): void
    {
        $script = $this->read(self::BUILD_SCRIPT);

        foreach (['vswhere.exe', 'vcvars64.bat', '/disasm', 'lfence', 'ENABLE_COLUMN_METADATA', 'ENABLE_FTS5',
            'extension=sqlite3', 'extension=pdo_sqlite', 'sha3_256'] as $needle) {
            self::assertStringContainsString($needle, $script, self::BUILD_SCRIPT . " no longer mentions $needle.");
        }
        self::assertMatchesRegularExpression(
            '/\$built\.Lfences -ne 0\) \{ throw/',
            $script,
            'build-sqlite.ps1 must throw on any lfence in the built DLL.',
        );
        self::assertMatchesRegularExpression(
            '/\$bundleVersion -ne \$manifest\.version\) \{\s*throw/',
            $script,
            'build-sqlite.ps1 must throw when the bundle ships a SQLite version other than the pin.',
        );
        self::assertMatchesRegularExpression(
            '/\$missing\.Count -gt 0 -or \$extra\.Count -gt 0\) \{.*?throw/s',
            $script,
            'build-sqlite.ps1 must throw when the built DLL\'s compile_options differ from the bundle\'s.',
        );
        self::assertStringContainsString(
            "StartsWith('COMPILER=',",
            $script,
            'build-sqlite.ps1 leaves COMPILER= out of the comparison, because the compiler is not pinned.',
        );
        self::assertStringContainsString('bundle_compile_options', $script);
    }

    public function testTheInstallerOverwritesTheBundleDllAfterCopyingTheBundle(): void
    {
        $installer = $this->read(self::INSTALLER);

        $bundleCopy = strpos($installer, "\nCopy-BundleFiles \$bundleDir (Join-Path \$runtimeDir 'frankenphp') \$bundleFiles");
        $build = strpos($installer, "deploy\\windows\\sqlite\\build-sqlite.ps1");
        $overwrite = strpos($installer, "-Destination (Join-Path \$runtimeDir 'frankenphp\\libsqlite3.dll') -Force");
        self::assertNotFalse($bundleCopy, 'build-installer.ps1 no longer copies the FrankenPHP bundle as expected.');
        self::assertNotFalse($build, 'build-installer.ps1 no longer runs build-sqlite.ps1.');
        self::assertNotFalse($overwrite, 'build-installer.ps1 no longer overwrites runtime\frankenphp\libsqlite3.dll.');
        self::assertGreaterThan(
            $bundleCopy,
            $overwrite,
            'The built DLL must be copied after the bundle, or the bundle copy puts the /Qspectre DLL back.',
        );
        self::assertMatchesRegularExpression(
            '/if \(-not \(Test-Path \$builtSqlite\) -or -not \(Test-Path \$sqliteRecord\)\) \{\s*throw/',
            $installer,
            'build-installer.ps1 must fail when the built DLL is missing.',
        );
        self::assertStringContainsString(
            "'windows\\sqlite',",
            $installer,
            'deploy\windows\sqlite is build-time material and belongs on the $junk trim list.',
        );
    }

    public function testBuildChecksTheToolchainAndVerifyInstallChecksTheDll(): void
    {
        self::assertStringContainsString(
            "windows\\sqlite\\build-sqlite.ps1') -CheckOnly",
            $this->read('deploy/build.ps1'),
            'deploy/build.ps1 must check for the Visual Studio C++ tools among the Windows prerequisites.',
        );
        self::assertStringContainsString(
            "Check 'libsqlite3.dll is the one the build produced'",
            $this->read('deploy/windows/installer/verify-install.ps1'),
        );
        self::assertStringContainsString('deploy/windows/sqlite/build-cache/', $this->read('.gitignore'));
    }
}
