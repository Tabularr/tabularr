<?php

declare(strict_types=1);

namespace Tests\Support\Process;

/**
 * A Windows job object that holds the test runner and every process it starts.
 *
 * A child joins its parent's job when it is created, and stays in it after that parent
 * exits. Git for Windows' bash starts a script in a new Windows process whose parent then
 * exits, so a tree kill such as Symfony Process's `taskkill /F /T` on a timeout never finds
 * it, while the job still lists it. The job ends what is left in it when the runner exits,
 * because nothing else holds its handle.
 */
final class WindowsProcessJob implements ProcessJob
{
    /** `JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE`. */
    private const int KILL_ON_JOB_CLOSE = 0x2000;

    /** `JobObjectExtendedLimitInformation`. */
    private const int EXTENDED_LIMIT_INFORMATION = 9;

    /** `JobObjectBasicProcessIdList`. */
    private const int BASIC_PROCESS_ID_LIST = 3;

    /** How many members one read lists. A full suite worker holds a handful at a time. */
    private const int MAX_LISTED = 4096;

    /** `PROCESS_TERMINATE` with `PROCESS_QUERY_LIMITED_INFORMATION` and `SYNCHRONIZE`. */
    private const int END_ACCESS = 0x0001 | 0x1000 | 0x00100000;

    /** What `WaitForSingleObject()` answers for a process that has exited. */
    private const int WAIT_OBJECT_0 = 0;

    /** How long an ended process is waited for, so its files are released when this returns. */
    private const int EXIT_WAIT_MILLISECONDS = 2000;

    private function __construct(
        private readonly \FFI $kernel32,
        private readonly \FFI\CData $job,
        private readonly int $self,
    ) {}

    /**
     * The job with this process in it, or why there is none.
     *
     * There is none off Windows, without the FFI extension, or when Windows refuses the job.
     */
    public static function forThisProcess(): self|string
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            return 'this platform has no job objects';
        }
        if (!extension_loaded('ffi') || !class_exists(\FFI::class)) {
            return 'the FFI extension is not loaded';
        }

        try {
            $kernel32 = \FFI::cdef(
                'typedef void *HANDLE;
                 typedef struct {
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
                 typedef struct {
                     uint64_t ReadOperationCount;
                     uint64_t WriteOperationCount;
                     uint64_t OtherOperationCount;
                     uint64_t ReadTransferCount;
                     uint64_t WriteTransferCount;
                     uint64_t OtherTransferCount;
                 } IO_COUNTERS;
                 typedef struct {
                     JOBOBJECT_BASIC_LIMIT_INFORMATION BasicLimitInformation;
                     IO_COUNTERS IoInfo;
                     size_t ProcessMemoryLimit;
                     size_t JobMemoryLimit;
                     size_t PeakProcessMemoryUsed;
                     size_t PeakJobMemoryUsed;
                 } JOBOBJECT_EXTENDED_LIMIT_INFORMATION;
                 typedef struct {
                     uint32_t NumberOfAssignedProcesses;
                     uint32_t NumberOfProcessIdsInList;
                     uintptr_t ProcessIdList[' . self::MAX_LISTED . '];
                 } JOBOBJECT_BASIC_PROCESS_ID_LIST;
                 HANDLE CreateJobObjectW(void *lpJobAttributes, void *lpName);
                 int SetInformationJobObject(HANDLE hJob, int JobObjectInformationClass, void *lpJobObjectInformation, uint32_t cbJobObjectInformationLength);
                 int QueryInformationJobObject(HANDLE hJob, int JobObjectInformationClass, void *lpJobObjectInformation, uint32_t cbJobObjectInformationLength, uint32_t *lpReturnLength);
                 int AssignProcessToJobObject(HANDLE hJob, HANDLE hProcess);
                 HANDLE GetCurrentProcess(void);
                 HANDLE OpenProcess(uint32_t dwDesiredAccess, int bInheritHandle, uint32_t dwProcessId);
                 int TerminateProcess(HANDLE hProcess, unsigned int uExitCode);
                 uint32_t WaitForSingleObject(HANDLE hHandle, uint32_t dwMilliseconds);
                 int QueryFullProcessImageNameW(HANDLE hProcess, uint32_t dwFlags, uint16_t *lpExeName, uint32_t *lpdwSize);
                 int CloseHandle(HANDLE hObject);',
                'kernel32.dll',
            );
            // @phpstan-ignore catch.swallowedException (the reason is the answer, and the guard reports it)
        } catch (\FFI\Exception $e) {
            return 'FFI could not reach kernel32: ' . $e->getMessage();
        }

        // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
        $job = $kernel32->CreateJobObjectW(null, null);
        if (!$job instanceof \FFI\CData || \FFI::isNull($job)) {
            return 'Windows refused to create a job object';
        }
        $limits = $kernel32->new('JOBOBJECT_EXTENDED_LIMIT_INFORMATION');
        // @phpstan-ignore property.notFound, property.nonObject (a struct FFI\CData exposes its fields)
        $limits->BasicLimitInformation->LimitFlags = self::KILL_ON_JOB_CLOSE;
        // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
        if ($kernel32->SetInformationJobObject($job, self::EXTENDED_LIMIT_INFORMATION, \FFI::addr($limits), \FFI::sizeof($limits)) === 0) {
            return 'Windows refused the job object limit';
        }
        // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
        $runner = $kernel32->GetCurrentProcess();
        // @phpstan-ignore method.notFound (bound dynamically by the cdef above)
        if ($kernel32->AssignProcessToJobObject($job, $runner) === 0) {
            return 'Windows refused to add this process to the job object';
        }

        $self = getmypid();

        return new self($kernel32, $job, $self === false ? 0 : $self);
    }

    public function members(): array
    {
        $list = $this->kernel32->new('JOBOBJECT_BASIC_PROCESS_ID_LIST');
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in forThisProcess())
        if ($this->kernel32->QueryInformationJobObject($this->job, self::BASIC_PROCESS_ID_LIST, \FFI::addr($list), \FFI::sizeof($list), null) === 0) {
            return [];
        }

        $members = [];
        // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
        $listed = $list->NumberOfProcessIdsInList;
        for ($i = 0; is_int($listed) && $i < $listed; $i++) {
            // @phpstan-ignore property.notFound, offsetAccess.nonOffsetAccessible (a struct FFI\CData exposes its fields)
            $pid = $list->ProcessIdList[$i];
            if (is_int($pid) && $pid !== $this->self) {
                $members[] = $pid;
            }
        }

        return $members;
    }

    public function end(int $pid): ?string
    {
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in forThisProcess())
        $handle = $this->kernel32->OpenProcess(self::END_ACCESS, 0, $pid);
        if (!$handle instanceof \FFI\CData || \FFI::isNull($handle)) {
            return null;
        }
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in forThisProcess())
        if ($this->kernel32->WaitForSingleObject($handle, 0) === self::WAIT_OBJECT_0) {
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in forThisProcess())
            $this->kernel32->CloseHandle($handle);

            return null;
        }

        $image = $this->imageOf($handle);
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in forThisProcess())
        $this->kernel32->TerminateProcess($handle, 1);
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in forThisProcess())
        $this->kernel32->WaitForSingleObject($handle, self::EXIT_WAIT_MILLISECONDS);
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in forThisProcess())
        $this->kernel32->CloseHandle($handle);

        return 'pid ' . $pid . ', ' . $image;
    }

    /** The full path of the process's executable, or `an unreadable executable`. */
    private function imageOf(\FFI\CData $handle): string
    {
        $buffer = $this->kernel32->new('uint16_t[1024]');
        $size = $this->kernel32->new('uint32_t');
        // @phpstan-ignore property.notFound (a scalar FFI\CData exposes cdata)
        $size->cdata = 1024;
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in forThisProcess())
        if ($this->kernel32->QueryFullProcessImageNameW($handle, 0, $buffer, \FFI::addr($size)) === 0) {
            return 'an unreadable executable';
        }
        // The buffer was zeroed, so the path ends at its first NUL.
        $converted = mb_convert_encoding(\FFI::string($buffer, \FFI::sizeof($buffer)), 'UTF-8', 'UTF-16LE');
        $path = strstr($converted, "\0", true);

        return $path === false || $path === '' ? 'an unreadable executable' : $path;
    }
}
