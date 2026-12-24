<?php

declare(strict_types=1);

/**
 * Time as the machine gave it to the gate, which every limit of a run counts.
 *
 * A loop that waits for a program turns every 30 ms or so when the processors have room. A turn
 * counts for 0.1 s at most, so a machine that starves, suspends, or pauses the gate's processes
 * slows this clock with them, and a program that hangs on a free machine still meets its limit.
 */
final class GateClock
{
    private const float TURN_SECONDS = 0.1;

    private float $counted = 0.0;
    private float $last;

    public function __construct()
    {
        $this->last = hrtime(true) / 1e9;
    }

    /** Counts the time since the last call and returns the sum. */
    public function tick(): float
    {
        $now = hrtime(true) / 1e9;
        $this->counted += min(self::TURN_SECONDS, $now - $this->last);
        $this->last = $now;

        return $this->counted;
    }
}

/** One program running beside the gate, with its output going to a file. */
final class GateProcess
{
    private ?int $exit = null;
    private float $ended = 0.0;
    /** What Windows counts of the process and of everything it starts, when it could be asked to. */
    private ?object $account = null;

    /** @param resource $process */
    private function __construct(
        private $process,
        public readonly int $pid,
        public readonly float $started,
        public readonly string $output,
    ) {}

    /**
     * Starts `$command` with stdin empty and both output streams going to `$output`.
     *
     * @param list<string> $command argv, never a shell string
     * @param array<string,string> $environment what to add to this process's own
     */
    public static function start(array $command, string $cwd, string $output, array $environment = [], ?string $errors = null): self
    {
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $command[0] = self::executable($command[0]);
        $process = proc_open(
            $command,
            [0 => ['file', $null, 'r'], 1 => ['file', $output, 'w'], 2 => $errors === null ? ['redirect', 1] : ['file', $errors, 'w']],
            $pipes,
            $cwd,
            self::environment($environment),
        );
        if (!is_resource($process)) {
            throw new GateRefusal('could not start ' . implode(' ', array_slice($command, 0, 3)));
        }

        $started = new self($process, proc_get_status($process)['pid'], microtime(true), $output);
        $started->account = GateJob::account($started->pid);

        return $started;
    }

    /**
     * Runs a program to its end and returns its exit code, or 124 past the limit on the gate's clock.
     *
     * @param list<string> $command
     * @param array<string,string> $environment
     */
    public static function runToEnd(array $command, string $cwd, string $output, float $limit, array $environment = [], ?string $errors = null): int
    {
        $process = self::start($command, $cwd, $output, $environment, $errors);
        $clock = new GateClock();
        while (($exit = $process->exit()) === null) {
            if ($clock->tick() > $limit) {
                $process->kill();

                return 124;
            }
            usleep(50_000);
        }

        return $exit;
    }

    /** The exit code, or null while it runs. */
    public function exit(): ?int
    {
        if ($this->exit === null) {
            $status = proc_get_status($this->process);
            if (!$status['running']) {
                $this->exit = $status['exitcode'];
                $this->ended = microtime(true);
                proc_close($this->process);
            }
        }

        return $this->exit;
    }

    public function seconds(): float
    {
        return ($this->exit === null ? microtime(true) : $this->ended) - $this->started;
    }

    /** The processor seconds of it and of everything it started, or null when the system does not say. */
    public function processor(): ?float
    {
        return $this->account === null ? null : GateJob::spentBy($this->account);
    }

    /** Ends it and everything it started. */
    public function kill(): void
    {
        self::killAll([$this]);
    }

    /**
     * Ends processes and everything they started, with one command, because a busy machine takes seconds to start it.
     *
     * @param list<self> $processes
     */
    public static function killAll(array $processes): void
    {
        $live = array_values(array_filter($processes, static fn(self $process): bool => $process->exit() === null));
        if ($live !== [] && DIRECTORY_SEPARATOR === '\\') {
            @exec('taskkill /F /T' . implode('', array_map(static fn(self $process): string => ' /PID ' . $process->pid, $live)) . ' >NUL 2>&1');
        }
        foreach ($live as $process) {
            @proc_terminate($process->process, 9);
            $process->exit = 124;
            $process->ended = microtime(true);
            proc_close($process->process);
        }
    }

    /**
     * The environment of a run with `$changes` applied.
     *
     * @param array<string,string> $changes
     * @return array<string,string>
     */
    public static function environment(array $changes): array
    {
        return $changes + GateEnvironment::base();
    }

    /**
     * The file a program name starts, found as `cmd.exe` finds it.
     *
     * `proc_open()` with an argv finds only `.exe` on Windows, and Composer is a `.bat` there.
     */
    public static function executable(string $name): string
    {
        return DIRECTORY_SEPARATOR !== '\\' || preg_match('~[/\\\\]~', $name) === 1
            ? $name
            : self::find($name, GateEnvironment::value('PATH')) ?? $name;
    }

    /** The file of a program on a Windows path, or null. */
    public static function find(string $name, string $path): ?string
    {
        foreach (explode(';', $path) as $folder) {
            foreach (['.exe', '.bat', '.cmd', '.com'] as $suffix) {
                $file = rtrim($folder, '/\\') . '\\' . $name . $suffix;
                if ($folder !== '' && is_file($file)) {
                    return $file;
                }
            }
        }

        return null;
    }
}

/** What a job and the whole machine used of the processors over the same seconds. */
final class GateMeter
{
    private readonly float $began;
    private readonly ?float $job;
    private readonly ?float $machine;

    public function __construct()
    {
        $this->began = microtime(true);
        $this->job = self::ofJob();
        $this->machine = GateJob::machine();
    }

    private static function ofJob(): ?float
    {
        $used = GateJob::used();

        return $used === null ? null : $used['user'] + $used['kernel'];
    }

    /**
     * How many processors each kept busy since the meter began, or null when that is not known.
     *
     * The shares are kept as measured and rounded only where a text prints them, because a long
     * landing that used little of the processors, as one does beside other landings on a busy
     * machine, rounded to 0.0 at one decimal, and its record then said the job used nothing.
     *
     * @return array{seconds: float, job: float, machine: float, processors: int}|null
     */
    public function used(): ?array
    {
        $seconds = max(0.1, microtime(true) - $this->began);
        $job = self::ofJob();
        $machine = GateJob::machine();

        return $this->job === null || $this->machine === null || $job === null || $machine === null ? null : [
            'seconds' => round($seconds, 1),
            'job' => ($job - $this->job) / $seconds,
            'machine' => ($machine - $this->machine) / $seconds,
            'processors' => GateCheck::processors(),
        ];
    }
}

/**
 * The job object a landing puts itself and everything it starts in.
 *
 * It ends what is left in it when the landing ends, however that ends, and `stop` ends it by name
 * at once. It also holds every process below normal CPU priority, or idle. Off Windows it is a
 * process group at a higher nice value, which `stop` signals, and a crash leaves what it started.
 */
final class GateJob
{
    /** Keeps the handle open until this process exits. */
    private static ?object $held = null;

    /**
     * Enters a job and returns what `end()` takes, with the priority it runs at.
     *
     * @return array{name: string, priority: string}
     */
    public static function enter(bool $idle = false): array
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $grouped = function_exists('posix_setpgid') && posix_setpgid(0, 0);
            @proc_nice($idle ? 19 : 10);

            return ['name' => $grouped ? 'group:' . getmypid() : 'none', 'priority' => $idle ? 'nice 19' : 'nice 10'];
        }
        $kernel32 = self::kernel32();
        if ($kernel32 === null) {
            return ['name' => 'none', 'priority' => 'normal, the FFI extension is not loaded'];
        }
        $name = 'Local\\tabularr-gate-' . getmypid() . '-' . bin2hex(random_bytes(4));
        $job = $kernel32->CreateJobObjectW(null, self::wide($kernel32, $name));
        $limits = $kernel32->new('EXTENDED_LIMITS');
        // PRIORITY_CLASS and KILL_ON_JOB_CLOSE. The class is BELOW_NORMAL or IDLE.
        $limits->Basic->LimitFlags = 0x20 | 0x2000;
        $limits->Basic->PriorityClass = $idle ? 0x40 : 0x4000;
        if ($job === null
            || $kernel32->SetInformationJobObject($job, 9, FFI::addr($limits), FFI::sizeof($limits)) === 0
            || $kernel32->AssignProcessToJobObject($job, $kernel32->GetCurrentProcess()) === 0) {
            return ['name' => 'none', 'priority' => 'normal, Windows refused the job object'];
        }
        self::$held = new ArrayObject([$kernel32, $job]);

        return ['name' => $name, 'priority' => $idle ? 'idle' : 'below normal'];
    }

    /**
     * The processor seconds of everything this job ran, or null when it is in none.
     *
     * @return array{user: float, kernel: float}|null
     */
    public static function used(): ?array
    {
        $kernel32 = self::$held === null ? null : self::kernel32();
        $used = $kernel32?->new('ACCOUNTING');
        if ($kernel32 === null || $used === null || $kernel32->QueryInformationJobObject(null, 1, FFI::addr($used), FFI::sizeof($used), null) === 0) {
            return null;
        }

        return ['user' => round($used->TotalUserTime / 1e7, 1), 'kernel' => round($used->TotalKernelTime / 1e7, 1)];
    }

    /**
     * Counts a process and everything it starts from now on, inside the job this process is in, or
     * returns null off Windows and when Windows refuses.
     *
     * It is counted from an instant after its start, when it has started nothing yet, because PHP and
     * Node take longer than that to begin. The count has no limit on it and ends nothing.
     */
    public static function account(int $pid): ?object
    {
        $kernel32 = DIRECTORY_SEPARATOR === '\\' ? self::kernel32() : null;
        // PROCESS_SET_QUOTA and PROCESS_TERMINATE, which entering a job takes.
        $process = $kernel32?->OpenProcess(0x0100 | 0x0001, 0, $pid);
        if ($kernel32 === null || $process === null) {
            return null;
        }
        $job = $kernel32->CreateJobObjectW(null, null);
        $entered = $job !== null && $kernel32->AssignProcessToJobObject($job, $process) !== 0;
        $kernel32->CloseHandle($process);
        if (!$entered) {
            $job === null || $kernel32->CloseHandle($job);

            return null;
        }

        return new class ($kernel32, $job) {
            public function __construct(public readonly FFI $kernel32, public readonly FFI\CData $job) {}

            public function __destruct()
            {
                $this->kernel32->CloseHandle($this->job);
            }
        };
    }

    /** The processor seconds of what {@see account()} counts, or null when Windows does not say. */
    public static function spentBy(object $account): ?float
    {
        $kernel32 = $account->kernel32 ?? null;
        $used = $kernel32 instanceof FFI ? $kernel32->new('ACCOUNTING') : null;

        return $used === null || $kernel32->QueryInformationJobObject($account->job, 1, FFI::addr($used), FFI::sizeof($used), null) === 0
            ? null
            : ($used->TotalUserTime + $used->TotalKernelTime) / 1e7;
    }

    /** The processor seconds of everything on the machine since it started, or null when that is not known. */
    public static function machine(): ?float
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            // Ticks of a hundredth, in user mode, nice, and kernel mode, then idle and waiting.
            $ticks = preg_split('/ +/', trim((string) @file('/proc/stat')[0])) ?: [];

            return count($ticks) < 8 ? null : ((int) $ticks[1] + (int) $ticks[2] + (int) $ticks[3] + (int) $ticks[6] + (int) $ticks[7]) / 100;
        }
        $kernel32 = self::kernel32();
        if ($kernel32 === null) {
            return null;
        }
        [$idle, $kernel, $user] = [$kernel32->new('uint64_t'), $kernel32->new('uint64_t'), $kernel32->new('uint64_t')];
        // What Windows calls kernel time holds the idle time.
        return $kernel32->GetSystemTimes(FFI::addr($idle), FFI::addr($kernel), FFI::addr($user)) === 0 ? null : ($kernel->cdata - $idle->cdata + $user->cdata) / 1e7;
    }

    /** Ends every process of a job another process entered. */
    public static function end(string $name): bool
    {
        if (str_starts_with($name, 'group:')) {
            return function_exists('posix_kill') && posix_kill(-(int) substr($name, 6), 9);
        }
        $kernel32 = DIRECTORY_SEPARATOR === '\\' && $name !== 'none' && $name !== '' ? self::kernel32() : null;
        // JOB_OBJECT_TERMINATE.
        $job = $kernel32?->OpenJobObjectW(0x8, 0, self::wide($kernel32, $name));

        return $kernel32 !== null && $job !== null && $kernel32->TerminateJobObject($job, 130) !== 0;
    }

    private static function kernel32(): ?FFI
    {
        static $kernel32 = null;
        if ($kernel32 !== null || !extension_loaded('ffi')) {
            return $kernel32;
        }
        try {
            return $kernel32 = FFI::cdef(
                'typedef struct {
                     int64_t PerProcessUserTimeLimit; int64_t PerJobUserTimeLimit; uint32_t LimitFlags;
                     size_t MinimumWorkingSetSize; size_t MaximumWorkingSetSize; uint32_t ActiveProcessLimit;
                     uintptr_t Affinity; uint32_t PriorityClass; uint32_t SchedulingClass;
                 } BASIC_LIMITS;
                 typedef struct { BASIC_LIMITS Basic; uint64_t Io[6]; size_t Memory[4]; } EXTENDED_LIMITS;
                 typedef struct {
                     int64_t TotalUserTime; int64_t TotalKernelTime; int64_t PeriodUserTime; int64_t PeriodKernelTime;
                     uint32_t TotalPageFaultCount; uint32_t TotalProcesses; uint32_t ActiveProcesses; uint32_t TotalTerminatedProcesses;
                 } ACCOUNTING;
                 int GetSystemTimes(uint64_t *idle, uint64_t *kernel, uint64_t *user);
                 int QueryInformationJobObject(void *job, int cls, void *info, uint32_t length, uint32_t *returned);
                 void *CreateJobObjectW(void *attributes, const uint16_t *name);
                 void *OpenJobObjectW(uint32_t access, int inherit, const uint16_t *name);
                 int SetInformationJobObject(void *job, int cls, void *info, uint32_t length);
                 int AssignProcessToJobObject(void *job, void *process);
                 int TerminateJobObject(void *job, uint32_t exit);
                 void *OpenProcess(uint32_t access, int inherit, uint32_t pid);
                 int CloseHandle(void *handle);
                 void *GetCurrentProcess(void);',
                'kernel32.dll',
            );
        } catch (FFI\Exception) {
            return null;
        }
    }

    private static function wide(FFI $ffi, string $text): FFI\CData
    {
        $wide = $ffi->new('uint16_t[' . (strlen($text) + 1) . ']');
        for ($i = 0; $i < strlen($text); $i++) {
            $wide[$i] = ord($text[$i]);
        }

        return $wide;
    }
}
