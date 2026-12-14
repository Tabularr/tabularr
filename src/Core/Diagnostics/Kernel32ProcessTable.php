<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Platform\HostPlatform;

/**
 * Lists the PHP processes on Windows through kernel32 and ntdll over FFI, in a few
 * milliseconds, where the CIM query {@see WindowsProcessTable} starts PowerShell for took 0.7 to
 * 1.4 s and held the web worker that asked for the top bar's memory figure.
 *
 * One Toolhelp32 snapshot gives every process's pid and image name. Only the rows the CIM query
 * would have kept are opened: an image name that contains `php`, the measuring process, and the
 * running binary's own name. Each one opened gives its working set through
 * `K32GetProcessMemoryInfo`, the figure CIM calls `WorkingSetSize`, and its command line through
 * `NtQueryInformationProcess` with `ProcessCommandLineInformation`, which needs no more than
 * `PROCESS_QUERY_LIMITED_INFORMATION`, the right Windows gives an account over its own processes.
 *
 * Null means FFI cannot answer: the platform is not Windows, the extension is missing or refused,
 * as `ffi.enable=preload` refuses it under PHP's built-in web server, a library would not bind,
 * or the snapshot listed nothing. A process that exits between the snapshot and its read, or that
 * this account may not open, is left out, as the CIM query leaves out what it cannot read.
 *
 * Every FFI call is `@`-suppressed and wrapped in a catch, for the reason
 * {@see FilesystemTypeReader} gives, because a figure that cannot be read only sends the caller to
 * PowerShell.
 */
final class Kernel32ProcessTable implements WindowsProcessSource
{
    /** `CreateToolhelp32Snapshot` flag for the process list. */
    private const int TH32CS_SNAPPROCESS = 0x2;

    /** `PROCESS_QUERY_LIMITED_INFORMATION`, enough for the command line. */
    private const int PROCESS_QUERY_LIMITED_INFORMATION = 0x1000;

    /** `PROCESS_VM_READ`, which `K32GetProcessMemoryInfo` asks for beside the right above. */
    private const int PROCESS_VM_READ = 0x0010;

    /** `ProcessCommandLineInformation`, the class that answers a process's command line, Windows 8.1 and later. */
    private const int PROCESS_COMMAND_LINE_INFORMATION = 60;

    /** The longest command line Windows allows is 32,767 UTF-16 code units, plus the header before it. */
    private const int COMMAND_LINE_BUFFER_BYTES = 65536 + 64;

    /** The bytes of the 260 UTF-16 code units of `szExeFile`. */
    private const int IMAGE_NAME_BYTES = 520;

    /**
     * The kernel32 and ntdll bindings, made once per process.
     *
     * @var array{0: \FFI, 1: \FFI}|null
     */
    private static ?array $bindings = null;

    /** Whether {@see self::$bindings} was tried and failed, so a process asks once. */
    private static bool $unavailable = false;

    private readonly HostPlatform $platform;

    public function __construct(?HostPlatform $platform = null)
    {
        $this->platform = $platform ?? HostPlatform::current();
    }

    public function phpProcesses(int $selfPid, string $binaryName): ?array
    {
        if (!$this->platform->isWindows()) {
            return null;
        }
        $bindings = self::bindings();
        if ($bindings === null) {
            return null;
        }
        [$kernel32, $ntdll] = $bindings;

        try {
            $listed = self::snapshot($kernel32);
            if ($listed === null) {
                return null;
            }

            $binary = strtolower($binaryName);
            $rows = [];
            foreach ($listed as $pid => $name) {
                $lower = strtolower($name);
                if ($pid !== $selfPid && !str_contains($lower, 'php') && ($binary === '' || $lower !== $binary)) {
                    continue;
                }

                $row = self::read($kernel32, $ntdll, $pid, $name);
                if ($row !== null) {
                    $rows[] = $row;
                }
            }

            return $rows;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A binding that misbehaves sends the caller to PowerShell, which is where it was before.
            return null;
        }
    }

    /**
     * Every process's image name, keyed by pid, or null when the snapshot lists nothing, which is
     * what a failed snapshot, `INVALID_HANDLE_VALUE`, gives, while a real one lists System.
     *
     * @return array<int, string>|null
     */
    private static function snapshot(\FFI $kernel32): ?array
    {
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
        $snapshot = @$kernel32->CreateToolhelp32Snapshot(self::TH32CS_SNAPPROCESS, 0);
        if (!$snapshot instanceof \FFI\CData || \FFI::isNull($snapshot)) {
            return null;
        }

        $listed = [];
        $entry = @$kernel32->new('PROCESSENTRY32W');
        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $entry->dwSize = \FFI::sizeof($entry);
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
        $more = @$kernel32->Process32FirstW($snapshot, \FFI::addr($entry));
        while ($more !== 0) {
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $pid = $entry->th32ProcessID;
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $name = $entry->szExeFile;
            if (is_int($pid) && $pid > 0 && $name instanceof \FFI\CData) {
                $listed[$pid] = self::utf16z(\FFI::string($name, self::IMAGE_NAME_BYTES));
            }
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
            $more = @$kernel32->Process32NextW($snapshot, \FFI::addr($entry));
        }
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
        @$kernel32->CloseHandle($snapshot);

        return $listed === [] ? null : $listed;
    }

    /**
     * The private memory this process has committed, in bytes, the figure Task Manager calls
     * Commit size and `K32GetProcessMemoryInfo` calls `PagefileUsage`: everything the process
     * allocated, PHP's heap, SQLite's pages, and every library's own allocations, without the
     * program files it shares. It is read through the handle `GetCurrentProcess` gives, which
     * needs no right and no close. Null means the platform is not Windows or FFI cannot answer.
     */
    public function ownPrivateBytes(): ?int
    {
        if (!$this->platform->isWindows()) {
            return null;
        }
        $bindings = self::bindings();
        if ($bindings === null) {
            return null;
        }
        $kernel32 = $bindings[0];

        try {
            $counters = @$kernel32->new('PROCESS_MEMORY_COUNTERS');
            $size = \FFI::sizeof($counters);
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $counters->cb = $size;
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
            $process = @$kernel32->GetCurrentProcess();
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
            if (!$process instanceof \FFI\CData || @$kernel32->K32GetProcessMemoryInfo($process, \FFI::addr($counters), $size) === 0) {
                return null;
            }
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $bytes = $counters->PagefileUsage;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A figure that cannot be read sends the caller to the PHP heap.
            return null;
        }

        return is_int($bytes) && $bytes > 0 ? $bytes : null;
    }

    /**
     * One process's row, or null when it cannot be opened, which is a process that has exited or
     * one this account may not read.
     *
     * @return array{ProcessId: int, Name: string, WorkingSetSize: int, CommandLine: string|null}|null
     */
    private static function read(\FFI $kernel32, \FFI $ntdll, int $pid, string $name): ?array
    {
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
        $process = @$kernel32->OpenProcess(self::PROCESS_QUERY_LIMITED_INFORMATION | self::PROCESS_VM_READ, 0, $pid);
        if (!$process instanceof \FFI\CData || \FFI::isNull($process)) {
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
            $process = @$kernel32->OpenProcess(self::PROCESS_QUERY_LIMITED_INFORMATION, 0, $pid);
        }
        if (!$process instanceof \FFI\CData || \FFI::isNull($process)) {
            return null;
        }

        try {
            return [
                'ProcessId'      => $pid,
                'Name'           => $name,
                'WorkingSetSize' => self::workingSet($kernel32, $process),
                'CommandLine'    => self::commandLine($ntdll, $process),
            ];
        } finally {
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
            @$kernel32->CloseHandle($process);
        }
    }

    /** The process's working set in bytes, or 0 when Windows does not give it. */
    private static function workingSet(\FFI $kernel32, \FFI\CData $process): int
    {
        $counters = @$kernel32->new('PROCESS_MEMORY_COUNTERS');
        $size = \FFI::sizeof($counters);
        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $counters->cb = $size;
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
        if (@$kernel32->K32GetProcessMemoryInfo($process, \FFI::addr($counters), $size) === 0) {
            return 0;
        }
        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $bytes = $counters->WorkingSetSize;

        return is_int($bytes) && $bytes > 0 ? $bytes : 0;
    }

    /**
     * The command line the process started with, or null when Windows does not give it, as CIM
     * gives null for a process it cannot read. The answer is a `UNICODE_STRING` at the start of
     * the buffer, whose text follows it in the same buffer.
     */
    private static function commandLine(\FFI $ntdll, \FFI\CData $process): ?string
    {
        $buffer = @$ntdll->new('uint8_t[' . self::COMMAND_LINE_BUFFER_BYTES . ']');
        $returned = @$ntdll->new('uint32_t[1]');
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in bindings())
        $status = @$ntdll->NtQueryInformationProcess($process, self::PROCESS_COMMAND_LINE_INFORMATION, $buffer, self::COMMAND_LINE_BUFFER_BYTES, $returned);
        // An NTSTATUS below zero is an error, such as a buffer too small or a right refused.
        if (!is_int($status) || $status < 0) {
            return null;
        }

        $header = @$ntdll->cast('UNICODE_STRING *', \FFI::addr($buffer))[0];
        if (!$header instanceof \FFI\CData) {
            return null;
        }
        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $length = $header->Length;
        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $characters = $header->Buffer;
        if (!is_int($length) || $length <= 0 || !$characters instanceof \FFI\CData || \FFI::isNull($characters)) {
            return null;
        }

        return self::utf16z(\FFI::string($characters, $length));
    }

    /**
     * UTF-16LE bytes as UTF-8, up to the first NUL code unit. The NUL is looked for at an even
     * offset only, because a zero byte at an odd one is the high half of an ASCII character.
     */
    private static function utf16z(string $bytes): string
    {
        $end = strlen($bytes) - strlen($bytes) % 2;
        $at = 0;
        while (($found = strpos($bytes, "\0\0", $at)) !== false) {
            if ($found % 2 === 0) {
                $end = $found;
                break;
            }
            $at = $found + 1;
        }

        return mb_convert_encoding(substr($bytes, 0, $end), 'UTF-8', 'UTF-16LE');
    }

    /**
     * The kernel32 and ntdll bindings, made once per process, or null when FFI cannot make them.
     *
     * @return array{0: \FFI, 1: \FFI}|null
     */
    private static function bindings(): ?array
    {
        if (self::$bindings !== null) {
            return self::$bindings;
        }
        if (self::$unavailable || !extension_loaded('ffi') || !class_exists(\FFI::class)) {
            self::$unavailable = true;

            return null;
        }

        try {
            $kernel32 = @\FFI::cdef(
                'typedef void *HANDLE;
                 typedef struct {
                     uint32_t dwSize;
                     uint32_t cntUsage;
                     uint32_t th32ProcessID;
                     uintptr_t th32DefaultHeapID;
                     uint32_t th32ModuleID;
                     uint32_t cntThreads;
                     uint32_t th32ParentProcessID;
                     int32_t pcPriClassBase;
                     uint32_t dwFlags;
                     uint16_t szExeFile[260];
                 } PROCESSENTRY32W;
                 typedef struct {
                     uint32_t cb;
                     uint32_t PageFaultCount;
                     size_t PeakWorkingSetSize;
                     size_t WorkingSetSize;
                     size_t QuotaPeakPagedPoolUsage;
                     size_t QuotaPagedPoolUsage;
                     size_t QuotaPeakNonPagedPoolUsage;
                     size_t QuotaNonPagedPoolUsage;
                     size_t PagefileUsage;
                     size_t PeakPagefileUsage;
                 } PROCESS_MEMORY_COUNTERS;
                 HANDLE CreateToolhelp32Snapshot(uint32_t dwFlags, uint32_t th32ProcessID);
                 int32_t Process32FirstW(HANDLE hSnapshot, PROCESSENTRY32W *lppe);
                 int32_t Process32NextW(HANDLE hSnapshot, PROCESSENTRY32W *lppe);
                 HANDLE OpenProcess(uint32_t dwDesiredAccess, int32_t bInheritHandle, uint32_t dwProcessId);
                 HANDLE GetCurrentProcess(void);
                 int32_t K32GetProcessMemoryInfo(HANDLE Process, PROCESS_MEMORY_COUNTERS *ppsmemCounters, uint32_t cb);
                 int32_t CloseHandle(HANDLE hObject);',
                'kernel32.dll',
            );
            $ntdll = @\FFI::cdef(
                'typedef void *HANDLE;
                 typedef struct {
                     uint16_t Length;
                     uint16_t MaximumLength;
                     uint16_t *Buffer;
                 } UNICODE_STRING;
                 int32_t NtQueryInformationProcess(HANDLE ProcessHandle, int32_t ProcessInformationClass, void *ProcessInformation, uint32_t ProcessInformationLength, uint32_t *ReturnLength);',
                'ntdll.dll',
            );
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A process whose FFI cannot reach kernel32 or ntdll asks PowerShell, as before.
            self::$unavailable = true;

            return null;
        }

        self::$bindings = [$kernel32, $ntdll];

        return self::$bindings;
    }
}
