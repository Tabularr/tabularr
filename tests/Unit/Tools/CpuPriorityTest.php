<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

/**
 * A lowered process and every process it starts run below normal CPU priority.
 *
 * Heavy runs start their workers with `proc_open()`, and on Windows that call starts each
 * child at normal priority whatever its parent's class. The test therefore reads a process
 * the lowered process starts. The suite itself runs lowered, so on Windows the grandchild
 * also reports its innermost job, which has to be a new one holding only the two processes.
 */
final class CpuPriorityTest extends TestCase
{
    /** Prints the priority of the process running it, and on Windows its innermost job. */
    private const string REPORT_PRIORITY = <<<'PHP'
        if (DIRECTORY_SEPARATOR !== '\\') {
            $fields = explode(' ', substr((string) strrchr((string) file_get_contents('/proc/self/stat'), ')'), 2));
            echo 'nice ' . $fields[16];
            return;
        }
        $k = FFI::cdef('
            typedef struct { int64_t a; int64_t b; uint32_t LimitFlags; size_t c; size_t d; uint32_t e; uintptr_t f; uint32_t PriorityClass; uint32_t g; } BASIC_LIMIT;
            typedef struct { int64_t a; int64_t b; int64_t c; int64_t d; uint32_t PageFaults; uint32_t TotalProcesses; uint32_t ActiveProcesses; uint32_t Terminated; } ACCOUNTING;
            void *GetCurrentProcess(void);
            uint32_t GetPriorityClass(void *hProcess);
            int QueryInformationJobObject(void *hJob, int cls, void *info, uint32_t len, uint32_t *ret);', 'kernel32.dll');
        $limit = $k->new('BASIC_LIMIT');
        $accounting = $k->new('ACCOUNTING');
        $k->QueryInformationJobObject(null, 2, FFI::addr($limit), FFI::sizeof($limit), null);
        $k->QueryInformationJobObject(null, 1, FFI::addr($accounting), FFI::sizeof($accounting), null);
        printf('class %x, job limit %x class %x, job processes %d', $k->GetPriorityClass($k->GetCurrentProcess()),
            $limit->LimitFlags, $limit->PriorityClass, $accounting->TotalProcesses);
        PHP;

    /** Chrome raises its own priority, so the limit has to hold against a process that asks for more. */
    public function testAProcessTheLoweredProcessStartsCannotRaiseItsOwnPriority(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('Windows only. Raising nice back takes a privilege elsewhere.');
        }

        $raise = <<<'PHP'
            $k = FFI::cdef('void *GetCurrentProcess(void); uint32_t GetPriorityClass(void *h); int SetPriorityClass(void *h, uint32_t c);', 'kernel32.dll');
            $k->SetPriorityClass($k->GetCurrentProcess(), 0x8000);
            printf('class %x', $k->GetPriorityClass($k->GetCurrentProcess()));
            PHP;
        $script = 'require ' . var_export(dirname(__DIR__, 3) . '/tools/cpu-priority.php', true) . ';'
            . 'lower_cpu_priority();'
            . '$child = proc_open([PHP_BINARY, "-r", ' . var_export($raise, true) . '], [1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes);'
            . 'echo stream_get_contents($pipes[1]), stream_get_contents($pipes[2]);'
            . 'proc_close($child);';

        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        proc_close($process);

        // 0x8000 asks for ABOVE_NORMAL_PRIORITY_CLASS, and 0x4000 is BELOW_NORMAL_PRIORITY_CLASS.
        self::assertSame('class ' . self::effectiveClass('4000'), $output);
    }

    public function testAProcessTheLoweredProcessStartsRunsBelowNormal(): void
    {
        [$before, $reported, $grandchild] = self::runLowered('lower_cpu_priority()', []);

        if (DIRECTORY_SEPARATOR === '\\') {
            self::assertSame('below normal', $reported);
            // 0x4000 is BELOW_NORMAL_PRIORITY_CLASS and 0x20 is JOB_OBJECT_LIMIT_PRIORITY_CLASS.
            self::assertSame('class ' . self::effectiveClass('4000') . ', job limit 20 class 4000, job processes 2', $grandchild);

            return;
        }

        $expected = 'nice ' . max(10, (int) substr($before, strlen('nice before ')));
        self::assertSame($expected, $reported);
        self::assertSame($expected, $grandchild);
    }

    /**
     * A session's own test run yields to a landing, so it runs idle outside the gate.
     */
    public function testATestRunOutsideAQueuedRunGoesIdle(): void
    {
        [$before, $reported, $grandchild] = self::runLowered('lower_cpu_priority(true)', [CPU_PRIORITY_QUEUED_RUN => '']);

        if (DIRECTORY_SEPARATOR === '\\') {
            self::assertSame('idle', $reported);
            // 0x40 is IDLE_PRIORITY_CLASS.
            self::assertSame('class 40, job limit 20 class 40, job processes 2', $grandchild);

            return;
        }

        self::assertSame('nice 19', $reported);
        self::assertSame('nice 19', $grandchild, $before);
    }

    /**
     * Inside a landing, the same test run keeps below normal.
     */
    public function testATestRunInsideAQueuedRunKeepsBelowNormal(): void
    {
        [$before, $reported, $grandchild] = self::runLowered('lower_cpu_priority(true)', [CPU_PRIORITY_QUEUED_RUN => '1']);

        if (DIRECTORY_SEPARATOR === '\\') {
            self::assertSame('below normal', $reported);
            self::assertSame('class ' . self::effectiveClass('4000') . ', job limit 20 class 4000, job processes 2', $grandchild);

            return;
        }

        $expected = 'nice ' . max(10, (int) substr($before, strlen('nice before ')));
        self::assertSame($expected, $reported);
        self::assertSame($expected, $grandchild);
    }

    /**
     * A run lowers itself and then each worker does. The second call adds nothing, or a
     * worker on Linux would reach nice 19, the value of a run outside the queue.
     */
    public function testAWorkerOfALoweredRunStaysAboveAnIdleRun(): void
    {
        [$before, $reported, $grandchild] = self::runLowered('lower_cpu_priority() . lower_cpu_priority(true)', [CPU_PRIORITY_QUEUED_RUN => '1']);

        if (DIRECTORY_SEPARATOR === '\\') {
            self::assertSame('below normalbelow normal', $reported);
            self::assertStringStartsWith('class ' . self::effectiveClass('4000') . ',', $grandchild);

            return;
        }

        $expected = 'nice ' . max(10, (int) substr($before, strlen('nice before ')));
        self::assertSame($expected . $expected, $reported);
        self::assertSame($expected, $grandchild);
    }

    /**
     * Runs `$call` in a child with `$changes` in its environment, and returns its three lines.
     *
     * The lines are the nice value before, what the call returned, and the report of a process
     * the lowered child starts.
     *
     * @param array<string, string> $changes
     * @return list<string>
     */
    private static function runLowered(string $call, array $changes): array
    {
        $script = 'require ' . var_export(dirname(__DIR__, 3) . '/tools/cpu-priority.php', true) . ';'
            . 'echo ' . (DIRECTORY_SEPARATOR === '\\' ? '""' : '"nice before ", explode(" ", substr(strrchr(file_get_contents("/proc/self/stat"), ")"), 2))[16]') . ', "\n";'
            . 'echo ' . $call . ', "\n";'
            . '$child = proc_open([PHP_BINARY, "-r", ' . var_export(self::REPORT_PRIORITY, true) . '],'
            . ' [1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes);'
            . 'echo stream_get_contents($pipes[1]), stream_get_contents($pipes[2]);'
            . 'proc_close($child);';

        // The child inherits the changes, because an environment array refuses a digit-only name
        // and overflows past 32,760 UTF-16 units on Windows, and a landing's can be that large.
        $before = [];
        foreach ($changes as $name => $value) {
            $before[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
        try {
            $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            self::assertSame(0, proc_close($process), $output);
        } finally {
            foreach ($before as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }

        $lines = explode("\n", $output);
        self::assertCount(3, $lines, $output);

        return $lines;
    }

    /**
     * The class a child of a new job with limit `$limit` runs at, beneath this test's own job.
     *
     * A job inside another can only lower its processes' priority. This suite runs idle outside
     * a landing, and a child of an idle run stays idle whatever its own job allows. A plain
     * child of this test reports the class this test passes on.
     */
    private static function effectiveClass(string $limit): string
    {
        $report = "\$k = FFI::cdef('void *GetCurrentProcess(void); uint32_t GetPriorityClass(void *h);', 'kernel32.dll');"
            . " printf('%x', \$k->GetPriorityClass(\$k->GetCurrentProcess()));";
        $process = proc_open([PHP_BINARY, '-r', $report], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $own = trim((string) stream_get_contents($pipes[1]));
        proc_close($process);

        return $own === '40' ? '40' : $limit;
    }
}
