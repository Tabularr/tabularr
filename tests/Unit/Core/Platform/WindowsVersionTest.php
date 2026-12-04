<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Platform;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Models\Result;
use App\Core\Platform\HostSystem;
use App\Core\Platform\WindowsVersion;
use App\Core\Process\CommandLine;
use PHPUnit\Framework\TestCase;

/**
 * The Windows version is the one Windows' own About page shows, read from what `reg query`
 * prints. The two answers below are rows of what Windows 11 25H2 and Windows 10 22H2 print.
 */
final class WindowsVersionTest extends TestCase
{
    private const string WINDOWS_11 = "\r\nHKEY_LOCAL_MACHINE\\SOFTWARE\\Microsoft\\Windows NT\\CurrentVersion\r\n"
        . "    SystemRoot    REG_SZ    C:\\WINDOWS\r\n"
        . "    BuildLabEx    REG_SZ    26100.1.amd64fre.ge_release.240331-1435\r\n"
        . "    CurrentBuild    REG_SZ    26200\r\n"
        . "    CurrentBuildNumber    REG_SZ    26200\r\n"
        . "    CurrentMajorVersionNumber    REG_DWORD    0xa\r\n"
        . "    CurrentVersion    REG_SZ    6.3\r\n"
        . "    DisplayVersion    REG_SZ    25H2\r\n"
        . "    EditionID    REG_SZ    Professional\r\n"
        . "    LCUVer    REG_SZ    10.0.26100.9168\r\n"
        . "    ProductName    REG_SZ    Windows 10 Pro\r\n"
        . "    ReleaseId    REG_SZ    2009\r\n"
        . "    UBR    REG_DWORD    0x23d0\r\n"
        . "    RegisteredOwner    REG_SZ    \r\n\r\n";

    private const string WINDOWS_10 = "\r\nHKEY_LOCAL_MACHINE\\SOFTWARE\\Microsoft\\Windows NT\\CurrentVersion\r\n"
        . "    CurrentBuild    REG_SZ    19045\r\n"
        . "    CurrentBuildNumber    REG_SZ    19045\r\n"
        . "    EditionID    REG_SZ    Professional\r\n"
        . "    ProductName    REG_SZ    Windows 10 Pro\r\n"
        . "    ReleaseId    REG_SZ    2009\r\n"
        . "    UBR    REG_DWORD    0x1ea6\r\n"
        . "    DisplayVersion    REG_SZ    22H2\r\n";

    protected function tearDown(): void
    {
        WindowsVersion::resetForTests();
    }

    /** Windows 11 kept "Windows 10" in the registry's product name, and its own About page says 11. */
    public function testWindowsElevenIsNamedByItsBuildAndNotByTheRegistrysName(): void
    {
        $version = WindowsVersion::fromRegistry(self::WINDOWS_11);

        self::assertNotNull($version);
        self::assertSame('Windows 11 Pro', $version->edition);
        self::assertSame('25H2', $version->version);
        self::assertSame('26200.9168', $version->osBuild());
        self::assertSame('Windows 11 Pro, version 25H2, build 26200.9168', $version->label());
    }

    public function testWindowsTenKeepsItsName(): void
    {
        $version = WindowsVersion::fromRegistry(self::WINDOWS_10);

        self::assertNotNull($version);
        self::assertSame('Windows 10 Pro, version 22H2, build 19045.7846', $version->label());
    }

    /** @return iterable<string, array{string, string}> */
    public static function otherAnswers(): iterable
    {
        yield 'a server, which the registry names rightly' => [
            "    CurrentBuildNumber    REG_SZ    20348\n    ProductName    REG_SZ    Windows Server 2022 Standard\n    DisplayVersion    REG_SZ    21H2\n    UBR    REG_DWORD    0xa9\n",
            'Windows Server 2022 Standard, version 21H2, build 20348.169',
        ];
        yield 'a server built after Windows 11' => [
            "    CurrentBuildNumber    REG_SZ    26100\n    ProductName    REG_SZ    Windows Server 2025 Datacenter\n    DisplayVersion    REG_SZ    24H2\n",
            'Windows Server 2025 Datacenter, version 24H2, build 26100',
        ];
        yield 'an older Windows 10, which has a release number and no version name' => [
            "    CurrentBuild    REG_SZ    17763\n    ProductName    REG_SZ    Windows 10 Enterprise LTSC 2019\n    ReleaseId    REG_SZ    1809\n    UBR    REG_DWORD    0x1\n",
            'Windows 10 Enterprise LTSC 2019, version 1809, build 17763.1',
        ];
        yield 'a key with neither a version nor a revision' => [
            "    CurrentBuildNumber    REG_SZ    9600\n    ProductName    REG_SZ    Windows 8.1 Pro\n",
            'Windows 8.1 Pro, build 9600',
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('otherAnswers')]
    public function testEveryOtherWindowsIsNamedAsItsKeySays(string $output, string $label): void
    {
        self::assertSame($label, WindowsVersion::fromRegistry($output)?->label());
    }

    /** An answer without the name or the build names nothing, so the caller falls back to the kernel's name. */
    public function testAnAnswerThatCannotBeReadIsNoVersion(): void
    {
        self::assertNull(WindowsVersion::fromRegistry(''));
        self::assertNull(WindowsVersion::fromRegistry("ERROR: The system was unable to find the specified registry key or value.\r\n"));
        self::assertNull(WindowsVersion::fromRegistry("    ProductName    REG_SZ    Windows 10 Pro\n"));
        self::assertNull(WindowsVersion::fromRegistry("    CurrentBuildNumber    REG_SZ    26100\n"));
        self::assertNull(WindowsVersion::fromRegistry("    CurrentBuildNumber    REG_SZ    many\n    ProductName    REG_SZ    Windows 10 Pro\n"));
    }

    /** The registry is asked through the Windows folder's own `reg.exe`, and a failed call is no version. */
    public function testTheRegistryIsAskedThroughTheWindowsFoldersOwnProgram(): void
    {
        $before = getenv('SystemRoot');
        putenv('SystemRoot=C:\Windows');
        try {
            $asked = [];
            $reader = self::createStub(CommandOutputReader::class);
            $reader->method('read')->willReturnCallback(static function (CommandLine $command) use (&$asked): Result {
                $asked[] = $command->argv();

                return count($asked) === 1 ? Result::successWithString(self::WINDOWS_11) : Result::commandFailure('refused');
            });

            self::assertSame('Windows 11 Pro', WindowsVersion::read($reader)?->edition);
            self::assertNull(WindowsVersion::read($reader));
            self::assertSame(['C:\Windows\System32\reg.exe', 'query', 'HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion'], $asked[0]);
        } finally {
            putenv($before === false ? 'SystemRoot' : 'SystemRoot=' . $before);
        }
    }

    /**
     * The registry is asked under a time limit, because the startup banner asks it while a page
     * waits, and on a loaded machine a page that waited past PHP's 30 seconds there was a
     * blank error page.
     */
    public function testTheRegistryIsAskedUnderATimeLimit(): void
    {
        $before = getenv('SystemRoot');
        putenv('SystemRoot=C:\Windows');
        try {
            $limits = [];
            $reader = self::createStub(CommandOutputReader::class);
            $reader->method('read')->willReturnCallback(static function (CommandLine $command, array $emptyExitCodes = [], ?float $limitSeconds = null) use (&$limits): Result {
                $limits[] = $limitSeconds;

                return Result::successWithString(self::WINDOWS_11);
            });

            WindowsVersion::read($reader);

            self::assertSame([(float) SettingsRegistry::WINDOWS_VERSION_READ_LIMIT_SECONDS], $limits);
        } finally {
            putenv($before === false ? 'SystemRoot' : 'SystemRoot=' . $before);
        }
    }

    /** The Status page and the startup banner never say "Windows NT 6.2", which is what PHP reads on Windows 10 and 11. */
    public function testTheSystemsNameIsWindowsOwnAndTheKernelsEverywhereElse(): void
    {
        $windows = WindowsVersion::fromRegistry(self::WINDOWS_11);

        self::assertSame('Windows 11 Pro, version 25H2, build 26200.9168 (AMD64)', HostSystem::labelFor($windows, 'Windows NT', '6.2', 'AMD64'));
        self::assertSame('Windows 11 Pro', HostSystem::nameFor($windows, 'Windows NT'));
        self::assertSame('Linux 6.12.48+deb13-amd64 (x86_64)', HostSystem::labelFor(null, 'Linux', '6.12.48+deb13-amd64', 'x86_64'));
        self::assertSame('Linux', HostSystem::nameFor(null, 'Linux'));
        self::assertSame('Windows NT 6.2 (AMD64)', HostSystem::labelFor(null, 'Windows NT', '6.2', 'AMD64'), 'A registry that cannot be read leaves what PHP says.');
    }
}
