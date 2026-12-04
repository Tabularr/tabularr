<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\AppProcessCommandLine;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Diagnostics\WindowsProcessSource;
use App\Core\Diagnostics\WindowsProcessTable;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\NoNativeWindowsProcesses;

/**
 * Selecting this app's processes out of a Win32 process table.
 *
 * The fixture is a trimmed capture from a Windows host, kept faithful in the two places
 * that decide the outcome: system rows have a `null` CommandLine, and the detached
 * spawn leaves a live `cmd.exe` whose command line quotes the scheduler's in full.
 * The second one is why matching on the command line alone listed a phantom second
 * scheduler.
 */
final class WindowsProcessTableTest extends TestCase
{
    public function testAnInvalidRowDoesNotHideTheFollowingAppProcess(): void
    {
        $json = (string) json_encode([
            'not a row',
            ['ProcessId' => 0],
            ['ProcessId' => 1, 'Name' => 'php.exe', 'WorkingSetSize' => 7, 'CommandLine' => 'php C:/Apps/Tabularr/bin/run.php'],
        ]);

        self::assertSame([1], array_keys($this->table()->parse($json, self::BIN_DIR, 2)));
    }

    private const string BIN_DIR = 'C:\\Apps\\Tabularr\\bin';

    /** @param list<array{ProcessId: int, Name: string, WorkingSetSize: int, CommandLine: string|null}> $rows */
    private function json(array $rows): string
    {
        return (string) json_encode($rows);
    }

    /** @return list<array{ProcessId: int, Name: string, WorkingSetSize: int, CommandLine: string|null}> */
    private function capturedTable(): array
    {
        return [
            ['ProcessId' => 0, 'Name' => 'System Idle Process', 'WorkingSetSize' => 8192, 'CommandLine' => null],
            ['ProcessId' => 4, 'Name' => 'System', 'WorkingSetSize' => 72126464, 'CommandLine' => null],
            [
                'ProcessId'      => 6100,
                'Name'           => 'frankenphp.exe',
                'WorkingSetSize' => 268435456,
                'CommandLine'    => 'C:\\Apps\\Tabularr\\frankenphp.exe run --config Caddyfile',
            ],
            [
                'ProcessId'      => 1224,
                'Name'           => 'php.exe',
                'WorkingSetSize' => 36446208,
                'CommandLine'    => 'C:\\php\\php.exe  C:\\Apps\\Tabularr/bin/background-runner.php  ',
            ],
            [
                'ProcessId'      => 1300,
                'Name'           => 'php.exe',
                'WorkingSetSize' => 512000000,
                'CommandLine'    => 'C:\\php\\php.exe C:\\Apps\\Tabularr/bin/task-worker.php 4471',
            ],
            // The dev server's detached spawn goes through cmd.exe, which stays alive
            // for the child's whole life and quotes its command line in full.
            [
                'ProcessId'      => 1180,
                'Name'           => 'cmd.exe',
                'WorkingSetSize' => 4927488,
                'CommandLine'    => '"C:\\Windows\\system32\\cmd.exe" /c "C:\\php\\php.exe '
                    . 'C:\\Apps\\Tabularr/bin/background-runner.php >> "C:\\Apps\\data\\background-runner.log" 2>&1"',
            ],
            [
                'ProcessId'      => 2400,
                'Name'           => 'php.exe',
                'WorkingSetSize' => 30000000,
                'CommandLine'    => 'C:\\php\\php.exe C:\\Checkouts\\other-app/bin/background-runner.php',
            ],
        ];
    }

    private function table(): WindowsProcessTable
    {
        return new WindowsProcessTable(new CommandOutputReader(), HostPlatform::Windows, new NoNativeWindowsProcesses());
    }

    public function testSelectsTheAppsOwnPhpProcesses(): void
    {
        $found = $this->table()->parse($this->json($this->capturedTable()), self::BIN_DIR, 6100);

        self::assertSame([6100, 1224, 1300], array_keys($found));
        self::assertSame(36446208, $found[1224]['bytes']);
        self::assertSame(512000000, $found[1300]['bytes']);
    }

    /**
     *  A process that MENTIONS a bin script is not a process that RUNS one. Without
     * the image-name test this cmd.exe wrapper is listed as a second scheduler.
     */
    public function testTheCmdWrapperAroundASchedulerIsNotASecondScheduler(): void
    {
        $found = $this->table()->parse($this->json($this->capturedTable()), self::BIN_DIR, 6100);

        self::assertArrayNotHasKey(1180, $found);
    }

    /** Another checkout's scheduler on the same box is not this app's memory. */
    public function testAForeignCheckoutIsNotOurs(): void
    {
        $found = $this->table()->parse($this->json($this->capturedTable()), self::BIN_DIR, 6100);

        self::assertArrayNotHasKey(2400, $found);
    }

    /**
     * The measuring process is kept whatever it is running. Under FrankenPHP its
     * command line names no bin script at all, and its working set is the figure the
     * widget's web row exists to report.
     */
    public function testTheMeasuringProcessIsKeptEvenThoughItRunsNoBinScript(): void
    {
        $found = $this->table()->parse($this->json($this->capturedTable()), self::BIN_DIR, 6100);

        self::assertArrayHasKey(6100, $found);
        self::assertSame(268435456, $found[6100]['bytes']);
    }

    /** A row without a command line (every system process) cannot be classified. */
    public function testRowsWithoutACommandLineAreSkipped(): void
    {
        $found = $this->table()->parse($this->json($this->capturedTable()), self::BIN_DIR, 6100);

        self::assertArrayNotHasKey(0, $found);
        self::assertArrayNotHasKey(4, $found);
    }

    /**
     * Output that is not a process table at all. PowerShell wrote an error, or the
     * codepage mangled it is "could not be read", never "this app has no processes".
     */
    public function testUnparseableOutputYieldsNothing(): void
    {
        self::assertSame([], $this->table()->parse('', self::BIN_DIR, 1));
        self::assertSame([], $this->table()->parse('The term is not recognized.', self::BIN_DIR, 1));
    }

    /** A single-row table serializes as one JSON object, not an array of one. */
    public function testASingleObjectIsNotMistakenForATable(): void
    {
        $one = (string) json_encode($this->capturedTable()[3]);

        self::assertSame([], $this->table()->parse($one, self::BIN_DIR, 6100));
    }

    /**
     *  The shape of the real install, captured on 2026-08-17: a spaced path under
     * `C:\Program Files`, so the script argument is quoted, and one process image
     * (`frankenphp.exe`) serving as both the web server and. Via `php-cli`. Its own
     * detached children. Selection has to survive the quotes here as well, since this
     * table is where a row's role is read from.
     *
     * @return list<array{ProcessId: int, Name: string, WorkingSetSize: int, CommandLine: string|null}>
     */
    private function installedTable(): array
    {
        $frankenphp = '"C:\\Program Files\\Tabularr\\runtime\\frankenphp\\frankenphp.exe"';

        return [
            [
                'ProcessId'      => 9900,
                'Name'           => 'frankenphp.exe',
                'WorkingSetSize' => 120737792,
                'CommandLine'    => $frankenphp . ' run --config "C:\\Program Files\\Tabularr\\Caddyfile" ',
            ],
            [
                'ProcessId'      => 23516,
                'Name'           => 'frankenphp.exe',
                'WorkingSetSize' => 71294976,
                'CommandLine'    => $frankenphp . ' php-cli "C:\\Program Files\\Tabularr/bin/background-runner.php"',
            ],
            [
                'ProcessId'      => 25692,
                'Name'           => 'frankenphp.exe',
                'WorkingSetSize' => 93634560,
                'CommandLine'    => $frankenphp . ' php-cli "C:\\Program Files\\Tabularr/bin/task-worker.php" 3',
            ],
        ];
    }

    public function testTheInstalledSpacedPathIsSelectedAndNamed(): void
    {
        $binDir = 'C:\\Program Files\\Tabularr\\bin';
        $found = $this->table()->parse($this->json($this->installedTable()), $binDir, 9900);

        self::assertSame([9900, 23516, 25692], array_keys($found));
        self::assertSame(
            'background-runner.php',
            AppProcessCommandLine::script($found[23516]['cmdline'], $binDir),
        );
        self::assertSame(
            'task-worker.php',
            AppProcessCommandLine::script($found[25692]['cmdline'], $binDir),
        );
        self::assertSame('3', AppProcessCommandLine::firstArgument($found[25692]['cmdline'], $binDir));
    }

    /** Nothing is asked of a host that has no Win32 process table. */
    public function testANonWindowsHostIsNotAsked(): void
    {
        $reader = new class extends CommandOutputReader {
            public bool $called = false;

            public function read(CommandLine $command, array $emptyExitCodes = [], ?float $limitSeconds = null): Result
            {
                $this->called = true;

                return Result::successWithString('');
            }
        };

        $table = new WindowsProcessTable($reader, HostPlatform::Linux);

        self::assertFalse($table->isSupported());
        self::assertSame([], $table->appProcesses(self::BIN_DIR, 1));
        self::assertFalse($reader->called);
    }

    /** A host that cannot be asked reports nothing, and reports it without throwing. */
    public function testACommandFailureYieldsNothing(): void
    {
        $reader = new class extends CommandOutputReader {
            public function read(CommandLine $command, array $emptyExitCodes = [], ?float $limitSeconds = null): Result
            {
                return Result::commandFailure('powershell.exe is not on PATH');
            }
        };

        self::assertSame([], (new WindowsProcessTable($reader, HostPlatform::Windows, new NoNativeWindowsProcesses()))->appProcesses(self::BIN_DIR, 1));
    }

    /** The reading goes through PowerShell's CIM provider, as argv rather than a shell string. */
    public function testTheProcessTableIsReadThroughPowerShell(): void
    {
        $reader = new class extends CommandOutputReader {
            /** @var list<string> */
            public array $argv = [];

            public function read(CommandLine $command, array $emptyExitCodes = [], ?float $limitSeconds = null): Result
            {
                $this->argv = $command->argv();

                return Result::successWithString('[]');
            }
        };

        (new WindowsProcessTable($reader, HostPlatform::Windows, new NoNativeWindowsProcesses()))->appProcesses(self::BIN_DIR, 1);

        self::assertSame('powershell.exe', $reader->argv[0] ?? '');
        self::assertContains('-NoProfile', $reader->argv);
        self::assertSame(WindowsProcessTable::query(1, basename(PHP_BINARY)), end($reader->argv));
        self::assertStringContainsString('ConvertTo-Json', implode(' ', $reader->argv));
    }

    /**
     * Only PHP processes and the measuring process are asked for, because only they can be the
     * app's. The whole table cost two to three times as much, measured on 2026-11-21.
     */
    public function testTheQueryAsksForPhpProcessesAndTheMeasuringOne(): void
    {
        self::assertSame(
            "ConvertTo-Json -InputObject @(Get-CimInstance Win32_Process -Filter \"Name LIKE '%php%' OR ProcessId = 4242\""
            . ' | Select-Object ProcessId,Name,WorkingSetSize,CommandLine) -Compress -Depth 2',
            WindowsProcessTable::query(4242, 'php.exe'),
        );
    }

    /**
     * When the measuring process is the only row the filter finds, the table still lists it.
     * The query asks for the measuring process alone here, through PowerShell itself, because
     * only PowerShell decides whether one row is written as an array.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testTheMeasuringProcessAloneIsStillATable(): void
    {
        $selfPid = getmypid();
        self::assertIsInt($selfPid);
        $query = str_replace("Name LIKE '%php%' OR ", '', WindowsProcessTable::query($selfPid, ''));
        self::assertStringContainsString('-Filter "ProcessId = ' . $selfPid . '"', $query);
        $output = (new CommandOutputReader())->read(
            CommandLine::create('powershell.exe')->with('-NoProfile', '-NonInteractive', '-NoLogo', '-Command', $query),
        );

        self::assertTrue($output->isSuccess(), $output->getMessage());

        $rows = $this->table()->parse($output->getValue(), self::BIN_DIR, $selfPid);

        self::assertSame([$selfPid], array_keys($rows));
    }

    /** A bundled runtime under a name without php is asked for by its name, as the parse keeps it. */
    public function testTheQueryAsksForARuntimeNamedWithoutPhp(): void
    {
        self::assertStringContainsString(
            "-Filter \"Name LIKE '%php%' OR ProcessId = 7 OR Name = 'tabularr-runtime.exe'\"",
            WindowsProcessTable::query(7, 'tabularr-runtime.exe'),
        );
    }

    /** A binary name that could break the WQL string is left out, and an empty one adds nothing. */
    public function testTheQueryLeavesOutANameItCannotQuote(): void
    {
        self::assertStringContainsString("-Filter \"Name LIKE '%php%' OR ProcessId = 7\" |", WindowsProcessTable::query(7, "it's.exe"));
        self::assertStringContainsString("-Filter \"Name LIKE '%php%' OR ProcessId = 7\" |", WindowsProcessTable::query(7, ''));
    }

    public function testMalformedProcessOutputYieldsNoProcesses(): void
    {
        $table = new WindowsProcessTable(self::createStub(CommandOutputReader::class), HostPlatform::Windows, new NoNativeWindowsProcesses());
        self::assertSame([], $table->parse('{broken', '/app/bin', 1));
    }

    /**
     * A native answer starts no program, which is what keeps the top bar's memory figure from
     * holding a web worker for the second PowerShell took. It counts the reads rather than timing
     * them, so the machine's load cannot change the verdict.
     */
    public function testANativeAnswerStartsNoProgram(): void
    {
        $reader = $this->countingReader();
        $native = new class ($this->capturedTable()) implements WindowsProcessSource {
            /** @param list<array{ProcessId: int, Name: string, WorkingSetSize: int, CommandLine: string|null}> $rows */
            public function __construct(private readonly array $rows) {}

            public function phpProcesses(int $selfPid, string $binaryName): array
            {
                return $this->rows;
            }
        };

        $found = (new WindowsProcessTable($reader, HostPlatform::Windows, $native))->appProcesses(self::BIN_DIR, 6100);

        self::assertSame(0, $reader->reads);
        self::assertSame([6100, 1224, 1300], array_keys($found));
        self::assertSame(512000000, $found[1300]['bytes']);
    }

    /**
     * The table the app builds on Windows reads kernel32, so it lists this process with its
     * working set and its command line and starts no program.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testTheDefaultTableOnWindowsReadsKernel32(): void
    {
        $selfPid = getmypid();
        self::assertIsInt($selfPid);
        $reader = $this->countingReader();

        $found = (new WindowsProcessTable($reader))->appProcesses(self::BIN_DIR, $selfPid);

        self::assertSame(0, $reader->reads);
        self::assertArrayHasKey($selfPid, $found);
        self::assertGreaterThan(0, $found[$selfPid]['bytes']);
        self::assertNotSame('', $found[$selfPid]['cmdline']);
    }

    /** @return CommandOutputReader&object{reads: int} */
    private function countingReader(): CommandOutputReader
    {
        return new class extends CommandOutputReader {
            public int $reads = 0;

            public function read(CommandLine $command, array $emptyExitCodes = [], ?float $limitSeconds = null): Result
            {
                $this->reads++;

                return Result::successWithString('[]');
            }
        };
    }
}
