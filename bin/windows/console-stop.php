<?php

declare(strict_types=1);

/**
 * Sends a Ctrl+Break to the console of a task worker on Windows, which asks the worker to write
 * the results its run holds and end.
 *
 *   php bin/windows/console-stop.php <pid>
 *
 * Exit codes: 0 or 0xC000013A = sent, 1 = bad arguments, 2 = the console of the process could
 * not be reached, 3 = the Ctrl+Break could not be sent, 4 = no FFI, 5 = the console holds another
 * program too, so nothing was sent.
 *
 * Only a process attached to a console can send its Ctrl+Break, so this script leaves the console
 * it was given, attaches to the one of the process, and sends it there.
 * {@see \App\Core\Process\WindowsConsoleStop::ask()} starts it, from Cancel and a run's time
 * limit, and `deploy/windows/stop-service.ps1` starts it for each task worker when the service
 * stops.
 *
 * A Ctrl+Break reaches every process of the console, so it is sent only to a console that holds
 * nothing but the process, the processes it started, and the one that started it, which for a
 * task worker is the `cmd.exe` that opened the hidden console. A process that shares a console
 * with anything else, such as a test runner or a person's own programs, gets nothing, and the
 * caller ends it as it did before. This script is on that console too when it sends, so the
 * Ctrl+Break may end it with the code a Ctrl+C gives, 0xC000013A, which says it was sent as 0
 * does. PHP's handler of a Ctrl+Break does not hold in a process that changed its console,
 * measured on Windows 10 with PHP 8.5 on 2026-12-22, so it sets none.
 *
 * It is boot-free, as `bin/check-port.php` is, because it runs while the service stops and while
 * a Cancel waits, and needs nothing of the app but FFI, which the rendered php.ini loads.
 */

$pid = (int) ($argv[1] ?? 0);
if ($pid < 1) {
    fwrite(STDERR, "usage: php bin/windows/console-stop.php <pid>\n");
    exit(1);
}
if (!extension_loaded('ffi')) {
    exit(4);
}

try {
    $kernel32 = FFI::cdef(
        'typedef struct {
             unsigned long dwSize;
             unsigned long cntUsage;
             unsigned long th32ProcessID;
             uintptr_t th32DefaultHeapID;
             unsigned long th32ModuleID;
             unsigned long cntThreads;
             unsigned long th32ParentProcessID;
             long pcPriClassBase;
             unsigned long dwFlags;
             char szExeFile[260];
         } PROCESSENTRY32;
         void *CreateToolhelp32Snapshot(unsigned long dwFlags, unsigned long th32ProcessID);
         int Process32First(void *hSnapshot, PROCESSENTRY32 *lppe);
         int Process32Next(void *hSnapshot, PROCESSENTRY32 *lppe);
         int CloseHandle(void *hObject);
         int FreeConsole(void);
         int AttachConsole(unsigned long dwProcessId);
         unsigned long GetConsoleProcessList(unsigned long *lpdwProcessList, unsigned long dwProcessCount);
         int GenerateConsoleCtrlEvent(unsigned long dwCtrlEvent, unsigned long dwProcessGroupId);
         void *GetCurrentProcess(void);
         int TerminateProcess(void *hProcess, unsigned int uExitCode);',
        'kernel32.dll',
    );
} catch (\Throwable) {
    exit(4);
}

/**
 * The process `$pid`, the one that started it, and every process it started, read from one
 * snapshot of the process list.
 *
 * @return array<int, true>
 */
function console_stop_family(FFI $kernel32, int $pid): array
{
    $parentOf = [];
    // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
    $snapshot = $kernel32->CreateToolhelp32Snapshot(0x2, 0);
    $entry = $kernel32->new('PROCESSENTRY32');
    // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
    $entry->dwSize = FFI::sizeof($entry);
    // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
    $more = $kernel32->Process32First($snapshot, FFI::addr($entry));
    while ($more !== 0) {
        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $child = $entry->th32ProcessID;
        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $parent = $entry->th32ParentProcessID;
        if (is_int($child) && is_int($parent)) {
            $parentOf[$child] = $parent;
        }
        // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
        $more = $kernel32->Process32Next($snapshot, FFI::addr($entry));
    }
    // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
    $kernel32->CloseHandle($snapshot);

    $starter = $parentOf[$pid] ?? 0;
    $family = [$pid => true];
    if ($starter > 0) {
        $family[$starter] = true;
    }
    $grew = true;
    while ($grew) {
        $grew = false;
        foreach ($parentOf as $child => $parent) {
            if (!isset($family[$child]) && $parent !== $starter && isset($family[$parent])) {
                $family[$child] = true;
                $grew = true;
            }
        }
    }

    return $family;
}

/** Leaves the console it attached to and ends this process with `$code`. */
function console_stop_end(FFI $kernel32, int $code): never
{
    // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
    $kernel32->FreeConsole();
    // @phpstan-ignore method.notFound, method.notFound (bound dynamically by the cdef above)
    $kernel32->TerminateProcess($kernel32->GetCurrentProcess(), $code);
    exit($code);
}

$family = console_stop_family($kernel32, $pid);
$family[getmypid()] = true;

// @phpstan-ignore method.notFound (bound dynamically by the cdef above)
$kernel32->FreeConsole();
// @phpstan-ignore method.notFound (bound dynamically by the cdef above)
if ($kernel32->AttachConsole($pid) === 0) {
    exit(2);
}

$attached = $kernel32->new('unsigned long[64]');
// @phpstan-ignore method.notFound (bound dynamically by the cdef above)
$count = $kernel32->GetConsoleProcessList($attached, 64);
$shared = !is_int($count) || $count < 1 || $count > 64;
for ($i = 0; !$shared && $i < $count; $i++) {
    $member = $attached[$i];
    $shared = !is_int($member) || !isset($family[$member]);
}
if ($shared) {
    console_stop_end($kernel32, 5);
}
// CTRL_BREAK_EVENT to every process of the console, which holds only the family read above.
// @phpstan-ignore method.notFound (bound dynamically by the cdef above)
$sent = $kernel32->GenerateConsoleCtrlEvent(1, 0) !== 0;
console_stop_end($kernel32, $sent ? 0 : 3);
