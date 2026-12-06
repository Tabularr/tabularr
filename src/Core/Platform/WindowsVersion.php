<?php

declare(strict_types=1);

namespace App\Core\Platform;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Lifecycle\ServerProcessMemo;
use App\Core\Process\CommandLine;
use App\Core\Process\ProcessEnvironment;
use App\Core\Utils\Json;

/**
 * The Windows edition, version, and build that Windows' own About page shows on this computer.
 *
 * `php_uname()` cannot be asked, because Windows tells a program that does not declare which
 * versions it knows that it runs on Windows 8, and the bundled FrankenPHP declares none. It then
 * reads "Windows NT 6.2 build 9200" on Windows 10 and Windows 11 alike. The registry key that
 * the About page reads holds the true values, and `reg query` prints them.
 *
 * Windows 11 kept "Windows 10" in the key's product name, so the name is corrected from the
 * build number, as Windows' own page does.
 */
final class WindowsVersion
{
    private const string KEY = 'HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion';

    /** The key under which a `php -S` server keeps what it read. */
    private const string MEMO_KEY = 'windows-version';

    /** The first build of Windows 11. */
    private const int FIRST_BUILD_OF_WINDOWS_11 = 22000;

    /** What this process read, which holds until Windows restarts, or false before the first read. */
    private static self|false|null $ofThisComputer = false;

    public function __construct(
        /** The edition, such as "Windows 11 Pro". */
        public readonly string $edition,
        /** The version, such as "24H2", or '' on a Windows that names none. */
        public readonly string $version,
        /** The build, such as 26100. */
        public readonly int $build,
        /** The build's update revision, such as 2314, or null when the key holds none. */
        public readonly ?int $revision,
    ) {}

    /**
     * The version of the computer this process runs on, or null when it is not Windows or cannot be read.
     *
     * A process asks the registry once. A `php -S` server runs each request from scratch, so it
     * keeps what it read in {@see ServerProcessMemo} for its later requests, as a FrankenPHP worker
     * keeps it in this class, and a read that failed is asked again on the next request.
     */
    public static function ofThisComputer(): ?self
    {
        if (self::$ofThisComputer === false) {
            self::$ofThisComputer = HostPlatform::current()->isWindows()
                ? self::readKept(ServerProcessMemo::forThisProcess(), static fn(): ?self => self::read(new CommandOutputReader()))
                : null;
        }

        return self::$ofThisComputer;
    }

    /**
     * The version an earlier request of this server kept, or what `$read` reads, which is kept when
     * it is one.
     *
     * @param \Closure(): ?self $read
     */
    public static function readKept(ServerProcessMemo $memo, \Closure $read): ?self
    {
        $kept = Json::decodeStored($memo->get(self::MEMO_KEY) ?? '', $error);
        if (is_array($kept) && is_string($kept['edition'] ?? null) && is_string($kept['version'] ?? null) && is_int($kept['build'] ?? null)) {
            $revision = $kept['revision'] ?? null;

            return new self($kept['edition'], $kept['version'], $kept['build'], is_int($revision) ? $revision : null);
        }
        $version = $read();
        $encoded = $version === null ? null : Json::encodeStored(['edition' => $version->edition, 'version' => $version->version, 'build' => $version->build, 'revision' => $version->revision]);
        if ($encoded !== null) {
            $memo->put(self::MEMO_KEY, $encoded);
        }

        return $version;
    }

    /** Asks the registry through `reg.exe` of the Windows folder itself, so no other program of that name is run. */
    public static function read(CommandOutputReader $reader): ?self
    {
        $windows = ProcessEnvironment::get('SystemRoot') ?? '';
        if ($windows === '') {
            return null;
        }
        $output = $reader->read(
            CommandLine::create($windows . '\System32\reg.exe')->with('query', self::KEY),
            [],
            SettingsRegistry::WINDOWS_VERSION_READ_LIMIT_SECONDS,
        );

        return $output->isSuccess() ? self::fromRegistry($output->getValue()) : null;
    }

    /** The version in what `reg query` printed of the key, or null when the name or the build is missing. */
    public static function fromRegistry(string $output): ?self
    {
        $values = [];
        foreach (preg_split('/\r\n|\n|\r/', $output) ?: [] as $line) {
            if (preg_match('/^\s+(\S+)\s+REG_(?:SZ|DWORD)\s+(.*?)\s*$/', $line, $match) === 1) {
                $values[$match[1]] = $match[2];
            }
        }

        $edition = $values['ProductName'] ?? '';
        $build = $values['CurrentBuildNumber'] ?? $values['CurrentBuild'] ?? '';
        if ($edition === '' || !ctype_digit($build)) {
            return null;
        }
        if ((int) $build >= self::FIRST_BUILD_OF_WINDOWS_11 && str_starts_with($edition, 'Windows 10 ')) {
            $edition = 'Windows 11 ' . substr($edition, strlen('Windows 10 '));
        }
        $revision = $values['UBR'] ?? '';

        return new self(
            $edition,
            $values['DisplayVersion'] ?? $values['ReleaseId'] ?? '',
            (int) $build,
            preg_match('/^0x[0-9a-f]+$/i', $revision) === 1 ? (int) hexdec($revision) : null,
        );
    }

    /** The build as the About page writes it under "OS build", such as "26100.2314". */
    public function osBuild(): string
    {
        return $this->build . ($this->revision === null ? '' : '.' . $this->revision);
    }

    /** The whole of it in one line, such as "Windows 11 Pro, version 24H2, build 26100.2314". */
    public function label(): string
    {
        return $this->edition . ($this->version === '' ? '' : ', version ' . $this->version) . ', build ' . $this->osBuild();
    }

    /** Lets a test read again. */
    public static function resetForTests(): void
    {
        self::$ofThisComputer = false;
    }
}
