<?php

declare(strict_types=1);

/**
 * Lowers the CPU priority of the repository's heavy runs: PHPUnit, PHPStan and Playwright.
 *
 * `tests/bootstrap.php`, `tools/phpstan-bootstrap.php` and `tools/playwright-run.php` call it, and
 * the merge gate's `GateJob` holds a landing the same way. It defines one constant and nothing
 * else at file scope, so `Tests\Unit\Tools\CpuPriorityTest` can load it in a child.
 */

/**
 * The variable the merge gate sets for every PHPUnit and PHPStan process it starts.
 *
 * Every other landing waits for the one at work, so its processes keep below normal priority
 * while the same tools run idle anywhere else.
 */
const CPU_PRIORITY_QUEUED_RUN = 'TABULARR_QUEUED_RUN';

/**
 * Puts this process and every process it starts at below-normal CPU priority, or at idle.
 *
 * A suite or an analysis keeps every core busy, and at normal priority it stalls the desktop.
 * Below normal costs an idle machine nothing, because an idle core runs any ready thread.
 * With `$yieldToQueue`, a process outside a queued run goes to idle instead, so a session's own
 * test run takes only the cores a landing leaves free. Windows starts each `proc_open()`
 * child at normal priority whatever its parent's class, so the limit is a job object, which
 * every descendant joins. Elsewhere children inherit nice.
 * Returns the priority the process runs at, with the reason when it stays normal.
 */
function lower_cpu_priority(bool $yieldToQueue = false): string
{
    $idle = $yieldToQueue && getenv(CPU_PRIORITY_QUEUED_RUN) !== '1';
    if (DIRECTORY_SEPARATOR !== '\\') {
        $target = $idle ? 19 : 10;
        // proc_nice() adds to the value a child inherits, so a process of a lowered landing that
        // added the full amount again would end at 19, where an idle run is.
        $current = function_exists('pcntl_getpriority') ? (int) @pcntl_getpriority() : 0;
        if ($current >= $target) {
            return 'nice ' . $current;
        }

        return @proc_nice($target - $current) ? 'nice ' . $target : 'normal, proc_nice() was refused';
    }

    if (!extension_loaded('ffi')) {
        return 'normal, the FFI extension is not loaded';
    }

    try {
        $kernel32 = FFI::cdef(
            'typedef struct {
                 int64_t PerProcessUserTimeLimit;
                 int64_t PerJobUserTimeLimit;
                 uint32_t LimitFlags;
                 size_t MinimumWorkingSetSize;
                 size_t MaximumWorkingSetSize;
                 uint32_t ActiveProcessLimit;
                 uintptr_t Affinity;
                 uint32_t PriorityClass;
                 uint32_t SchedulingClass;
             } JOBOBJECT_BASIC_LIMIT_INFORMATION;
             void *CreateJobObjectW(void *lpJobAttributes, void *lpName);
             int SetInformationJobObject(void *hJob, int JobObjectInformationClass, void *lpJobObjectInformation, uint32_t cbJobObjectInformationLength);
             int AssignProcessToJobObject(void *hJob, void *hProcess);
             void *GetCurrentProcess(void);',
            'kernel32.dll',
        );
    } catch (FFI\Exception $e) {
        return 'normal, FFI could not reach kernel32: ' . $e->getMessage();
    }

    // The handle stays open until this process exits, and the job lives while any member runs.
    $job = $kernel32->CreateJobObjectW(null, null);
    if ($job === null) {
        return 'normal, Windows refused to create a job object';
    }

    $limits = $kernel32->new('JOBOBJECT_BASIC_LIMIT_INFORMATION');
    $limits->LimitFlags    = 0x20;   // JOB_OBJECT_LIMIT_PRIORITY_CLASS
    $limits->PriorityClass = $idle ? 0x40 : 0x4000; // IDLE_PRIORITY_CLASS or BELOW_NORMAL_PRIORITY_CLASS
    $basicLimitInformation = 2;
    if ($kernel32->SetInformationJobObject($job, $basicLimitInformation, FFI::addr($limits), FFI::sizeof($limits)) === 0) {
        return 'normal, Windows refused the job object priority limit';
    }
    if ($kernel32->AssignProcessToJobObject($job, $kernel32->GetCurrentProcess()) === 0) {
        return 'normal, Windows refused to add this process to the job object';
    }

    return $idle ? 'idle' : 'below normal';
}
