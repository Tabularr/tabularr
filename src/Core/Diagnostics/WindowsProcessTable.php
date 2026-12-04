<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Config\SettingsRegistry;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * The Windows half of which processes this app is running and how big they are, which
 * {@see ProcessMemoryReader} answers from `/proc` on Linux.
 *
 * Without it the memory widget on Windows shows one row, because `isSupported()` is false
 * there, so the probe falls back to this PHP thread's own arena and every background process
 * and task worker is absent, while the Schedules page, reading the lease, reports one alive
 * with a pid. Two surfaces disagreeing about whether a process exists is worse than a widget
 * that says it cannot measure.
 *
 * Windows has no `/proc`, and PHP has no function for another process's working set, so the
 * table is read through kernel32 and ntdll over FFI by {@see Kernel32ProcessTable}, which takes
 * at most a few tens of milliseconds and starts no program. A process whose FFI cannot reach
 * them, such as PHP's built-in web server under `ffi.enable=preload`, asks CIM through
 * PowerShell instead, which took
 * 0.7 to 1.4 s from the dev preview and held the web worker that asked for the top bar's memory
 * figure. Measured per call on a Windows host under PHP 8.5, the FFI read with about 700 processes
 * and the others with 428:
 *
 * | source                                  | cost    | verdict                             |
 * |-----------------------------------------|---------|-------------------------------------|
 * | kernel32 and ntdll over FFI             | 25 to 30 ms | used                            |
 * | `Get-CimInstance Win32_Process` as JSON | 310 ms  | used without FFI                    |
 * | `wmic process get`                      | 270 ms  | WMIC is deprecated and absent by default |
 * | `tasklist /FO CSV`                      | 400 ms  | no command line, so no roles        |
 * | plain `cmd /c exit`, the spawn floor    | 16 ms   |                                     |
 *
 * Only PHP processes are asked for, through {@see query()}, because a process that runs one of
 * the app's scripts is a PHP interpreter, as the last paragraph says.
 *
 * The FFI read's cost is the process snapshot, which grows with the number of processes on the
 * machine. It took 25 to 30 ms with about 700 processes on the development host, and the whole
 * memory figure took 9 to 22 ms on a newly installed Windows 11 machine. The CIM query's floor is
 * the WMI connection rather than the spawn. Three hundred milliseconds is too much for a figure the
 * layout renders on every page, which is why {@see AppMemoryProbe} memoizes a Windows snapshot for
 * {@see SettingsRegistry::APP_MEMORY_SNAPSHOT_TTL_SECONDS_WINDOWS} rather than
 * the two seconds the free `/proc` read gets.
 *
 * The output is JSON rather than CSV, because the console codepage cannot reach it. A
 * PowerShell child writes its output in the console codepage, OEM 437 here, which has
 * already cost this codebase a batch of files whose names contained `é`. Windows
 * PowerShell's `ConvertTo-Json` escapes every non-ASCII character as `\uXXXX`, so the bytes
 * on the pipe are ASCII whatever the console is set to, and `json_decode()` puts the
 * original characters back. It also survives a command line containing a comma, a quote or a
 * newline, which a CSV split on lines does not.
 *
 * A process that mentions a bin script is not a process that runs one. Under the built-in
 * dev server the detached spawn goes through a `cmd.exe /c "..."` wrapper that stays alive
 * for the child's whole life, and its command line quotes the child's in full. Matching on
 * the command line alone lists it as a second background process of a few MB. The image name
 * settles it, because a process running one of these scripts is itself a PHP interpreter.
 */
final class WindowsProcessTable implements SpawnedProcessTable
{
    /**
     * Asks CIM for the PHP processes at once, then keeps the four fields that are read.
     *
     * `Select-Object` runs before `ConvertTo-Json`, because a raw `Win32_Process` object
     * serializes dozens of fields per row, which is about 30 times the payload for the four
     * that are read. {@see query()} puts the WQL filter after the class name. The rows reach
     * `ConvertTo-Json` as one array through `-InputObject`, because a pipe of one row writes a
     * bare object, and the measuring process alone is one row.
     */
    private const string QUERY_HEAD = 'ConvertTo-Json -InputObject @(Get-CimInstance Win32_Process -Filter ';

    private const string QUERY_TAIL
        = ' | Select-Object ProcessId,Name,WorkingSetSize,CommandLine)'
        . ' -Compress -Depth 2';

    /** A process image name that can stand in a WQL string literal as it is. */
    private const string PLAIN_IMAGE_NAME = '/^[A-Za-z0-9._-]+$/';

    private readonly HostPlatform $platform;

    private readonly WindowsProcessSource $native;

    /**
     * The native source is a parameter for the reason the platform is: a test on a Windows host
     * that drives the PowerShell branch gives a source that cannot answer.
     */
    public function __construct(
        private readonly CommandOutputReader $reader,
        ?HostPlatform $platform = null,
        ?WindowsProcessSource $native = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
        $this->native = $native ?? new Kernel32ProcessTable($this->platform);
    }

    /**
     * Whether this host can be asked at all.
     *
     * The platform is a constructor parameter for the reason
     * {@see \App\Library\Watch\WatcherCapability} takes one: the branch that matters is
     * the one the test host is not on.
     */
    public function isSupported(): bool
    {
        return $this->platform->isWindows();
    }

    /**
     * Every process this app is running out of `$binDir`, plus the measuring process, keyed
     * by pid.
     *
     * It is best-effort, like the `/proc` reader. An empty array means the host could not be
     * asked, which the caller renders as a degraded snapshot rather than as an app with no
     * processes.
     *
     * @param string $binDir The absolute path of the app's bin/ directory.
     * @param int    $selfPid The measuring process, kept although it runs no bin script.
     * @return array<int, array{cmdline: string, bytes: int}>
     */
    public function appProcesses(string $binDir, int $selfPid): array
    {
        if (!$this->isSupported()) {
            return [];
        }

        // kernel32 answers in milliseconds without starting a program, so PowerShell is asked
        // only by a process whose FFI cannot reach it.
        $rows = $this->native->phpProcesses($selfPid, basename(PHP_BINARY));
        if ($rows !== null) {
            return $this->select($rows, $binDir, $selfPid);
        }

        $output = $this->reader->read(
            CommandLine::create('powershell.exe')
                ->with('-NoProfile', '-NonInteractive', '-NoLogo', '-Command', self::query($selfPid, basename(PHP_BINARY))),
        );
        if ($output->isFailure()) {
            // There is nothing to log this to and nothing to decide, because the widget's
            // fallback row already tells the reader that other processes could not be
            // measured.
            return [];
        }

        return $this->parse($output->getValue(), $binDir, $selfPid);
    }

    /**
     * The PowerShell command that lists the PHP processes, the measuring process and any process
     * named as the running binary is, which are the only rows {@see parse()} can keep.
     *
     * Asking CIM for every process cost 1.1 to 1.7 s from PHP on a Windows host with 560
     * processes on 2026-11-21, and asking for these 24 cost 0.47 to 0.54 s. The difference is
     * the 380 KB of JSON that PowerShell writes and PHP reads for the whole table.
     */
    public static function query(int $selfPid, string $binaryName): string
    {
        $filter = "Name LIKE '%php%' OR ProcessId = " . max(0, $selfPid);
        if ($binaryName !== '' && !str_contains(strtolower($binaryName), 'php') && preg_match(self::PLAIN_IMAGE_NAME, $binaryName) === 1) {
            $filter .= " OR Name = '" . $binaryName . "'";
        }

        return self::QUERY_HEAD . '"' . $filter . '"' . self::QUERY_TAIL;
    }

    /** Longer than `/proc` gets, because one reading costs about 300 ms. */
    public function readingSeconds(): int
    {
        return SettingsRegistry::APP_MEMORY_SNAPSHOT_TTL_SECONDS_WINDOWS;
    }

    /**
     * Picks this app's rows out of a `ConvertTo-Json` process table.
     *
     * It is public so the selection can be driven from a captured table, including the
     * `cmd.exe` wrapper and a background process from another checkout that a Windows box
     * happens to be running, neither of which a test can produce on demand.
     *
     * @return array<int, array{cmdline: string, bytes: int}>
     */
    public function parse(string $json, string $binDir, int $selfPid): array
    {
        $decoded = Json::decodeValue($json, $jsonError);

        return is_array($decoded) ? $this->select($decoded, $binDir, $selfPid) : [];
    }

    /**
     * This app's rows out of a list of process rows, as CIM or {@see WindowsProcessSource} gives
     * them.
     *
     * @param array<mixed> $rows
     * @return array<int, array{cmdline: string, bytes: int}>
     */
    private function select(array $rows, string $binDir, int $selfPid): array
    {
        $found = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $pid = Cast::toInt($row['ProcessId'] ?? 0);
            if ($pid < 1) {
                continue;
            }

            $cmdline = trim(Cast::toString($row['CommandLine'] ?? ''));
            $isSelf = $pid === $selfPid;
            if (!$isSelf && !$this->runsAppScript($cmdline, Cast::toString($row['Name'] ?? ''), $binDir)) {
                continue;
            }

            $found[$pid] = ['cmdline' => $cmdline, 'bytes' => Cast::toInt($row['WorkingSetSize'] ?? 0)];
        }

        return $found;
    }

    /**
     * Whether this row is a PHP interpreter running one of the app's `bin/` scripts.
     *
     * Both halves are required, as the class docblock says about the `cmd.exe` wrapper. The
     * image test asks whether the name contains php, which covers `php.exe`, `php-win.exe`,
     * `php-cgi.exe` and `frankenphp.exe`, plus the running process's own binary by name, so
     * a bundled runtime shipped under another name matches itself.
     */
    private function runsAppScript(string $cmdline, string $imageName, string $binDir): bool
    {
        if ($cmdline === '' || !AppProcessCommandLine::runsAppScript($cmdline, $binDir)) {
            return false;
        }

        $name = strtolower($imageName);

        return str_contains($name, 'php') || $name === strtolower(basename(PHP_BINARY));
    }
}
