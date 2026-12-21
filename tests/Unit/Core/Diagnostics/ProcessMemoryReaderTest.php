<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\MemoryMetric;
use App\Core\Diagnostics\ProcessMemoryReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Exercises the `/proc` parsing against a fixture tree.
 *
 * Production reads a real Linux /proc, which no test on any other OS can touch.
 * hence the injectable root. The fixtures reproduce the exact file shapes the
 * kernel emits (aligned columns, a ' kB' unit, NUL-separated cmdline), because
 * every one of those details is something the parser could get wrong silently:
 * a bad read here does not fail, it reports a plausible wrong number.
 */
final class ProcessMemoryReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;
    public function testANonnumericDirectoryDoesNotEndProcessDiscovery(): void
    {
        $this->makeProcess('100', 1, null, 'php /srv/app/bin/run.php');
        $this->makeProcess('200', 2, null, 'php /srv/app/bin/run.php');

        self::assertSame([100, 200], array_keys($this->reader()->discoverAppProcesses('/srv/app/bin', 300)));
    }

    public function testAMissingCommandLineIsSkippedBeforeTheFollowingProcess(): void
    {
        $this->makeProcess('100', 1, null);
        $this->makeProcess('200', 2, null, 'php /srv/app/bin/run.php');

        self::assertSame([200], array_keys($this->reader()->discoverAppProcesses('/srv/app/bin', 300)));
    }

    public function testOnlyWholeCaseInsensitivePssLinesCountAsResidentMemory(): void
    {
        $this->writeSelfSmaps(
            "7f3c00123000-7f3c01123000 rw-p 00000000 00:00 0\nPss: 900 kB trailing-junk\n"
            . "7f3d00123000-7f3d01123000 rw-p 00000000 00:00 0\npss: 7 kb\n",
        );
        $totals = $this->reader()->selfMappingTotals();

        self::assertNotNull($totals);
        self::assertSame(7 * 1024, $totals['anonymous']);
    }

    public function testAPrefixedMappingHeaderDoesNotCreateAResidentMapping(): void
    {
        $this->writeSelfSmaps('junk ' . $this->smapsMapping('7f3c00123000', '7f3c01123000', '', 7));

        self::assertNull($this->reader()->selfMappingTotals());
    }

    public function testAValidStartAndOverflowingEndDoNotCreateAMapping(): void
    {
        $this->writeSelfSmaps($this->smapsMapping('7f3c00123000', 'ffffffffff601000', '', 7));

        self::assertNull($this->reader()->selfMappingTotals());
    }

    private string $procRoot = '';

    protected function setUp(): void
    {
        $this->procRoot = $this->createTemporaryDirectory('proc-fixture') . '/proc-fixture';
        mkdir($this->procRoot . '/self', 0777, true);
    }

    /** Writes one fixture process directory. */
    private function makeProcess(string $name, ?int $pssKb, ?int $rssKb, string $cmdline = ''): void
    {
        $dir = $this->procRoot . '/' . $name;
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        if ($pssKb !== null) {
            // Trimmed to the fields that matter; the real file has ~25 more.
            file_put_contents($dir . '/smaps_rollup', implode("\n", [
                '55a1e0c00000-7ffd1f7f2000 ---p 00000000 00:00 0                          [rollup]',
                'Rss:              204800 kB',
                'Pss:              ' . $pssKb . ' kB',
                'Pss_Anon:         100000 kB',
                'Shared_Clean:      40000 kB',
            ]) . "\n");
        }

        if ($rssKb !== null) {
            file_put_contents($dir . '/status', implode("\n", [
                'Name:	php',
                'State:	S (sleeping)',
                'VmPeak:	  900000 kB',
                'VmSize:	  800000 kB',
                'VmRSS:	  ' . $rssKb . ' kB',
                'Threads:	1',
            ]) . "\n");
        }

        if ($cmdline !== '') {
            file_put_contents($dir . '/cmdline', str_replace(' ', "\0", $cmdline) . "\0");
        }
    }

    private function reader(): ProcessMemoryReader
    {
        return new ProcessMemoryReader($this->procRoot);
    }

    /** One smaps mapping at an explicit address. The classifier's only inputs. */
    private function smapsMapping(string $startHex, string $endHex, string $path, int $pssKb): string
    {
        return "{$startHex}-{$endHex} rw-p 00000000 00:00 0                          {$path}\n"
            . "Rss:                {$pssKb} kB\n"
            . "Pss:                {$pssKb} kB\n";
    }

    private function writeSelfSmaps(string $contents): void
    {
        file_put_contents($this->procRoot . '/self/smaps', $contents);
    }

    /**
     * The Go-heap signature is a half-open address range and both ends matter: too
     * loose a range would swallow the brk heap (~0x55…, just above a PIE binary) or
     * glibc's mmap region (~0x7f…) and report C memory as the Go runtime.
     */
    public function testGoHeapClassificationIsBoundedOnBothEnds(): void
    {
        $this->writeSelfSmaps(
            $this->smapsMapping('bff0000000', 'bff4000000', '', 11)      // just below the base. Not Go
            . $this->smapsMapping('c000000000', 'c004000000', '', 23)    // the base itself. Go
            . $this->smapsMapping('1c000000000', '1c004000000', '', 31)  // inside the range. Go
            . $this->smapsMapping('20000000000', '20004000000', '', 41), // the ceiling. Not Go
        );

        $totals = (new ProcessMemoryReader($this->procRoot))->selfMappingTotals();

        self::assertNotNull($totals);
        self::assertSame((23 + 31) * 1024, $totals['go_heap']);
        self::assertSame((11 + 23 + 31 + 41) * 1024, $totals['anonymous'], 'go_heap is a subset of anonymous, not separate from it');
    }

    /**
     * 64 MiB alignment is glibc's per-thread heap signature. But only as a NAME in
     * the diagnostic list. An unaligned anonymous mapping stays plain 'anonymous'.
     */
    public function testAlignmentNamesMallocArenasInTheDiagnosticList(): void
    {
        $this->writeSelfSmaps(
            $this->smapsMapping('7f3c00000000', '7f3c04000000', '', 50)   // 64 MiB-aligned
            . $this->smapsMapping('7f3c00123000', '7f3c01123000', '', 40) // unaligned
            . $this->smapsMapping('7ffd1f7d0000', '7ffd1f7f2000', '[stack]', 30),
        );

        $totals = (new ProcessMemoryReader($this->procRoot))->selfMappingTotals();

        self::assertNotNull($totals);
        $kinds = array_map(static fn(array $entry): string => $entry['kind'], $totals['largest']);
        self::assertSame(['malloc_arena', 'anonymous', 'stack'], $kinds);
        self::assertSame(0x4000000, $totals['largest'][0]['size'], 'size is the address-space extent, not the PSS');
    }

    /**
     * A mapped database is file-backed but is NOT program floor: on a production server a
     * 3 GB mercure.db with 47 MB resident landed in "Program + shared libraries",
     * inflating the unreleasable floor by memory that pruning one file reclaims.
     * The split must also survive the kernel's ' (deleted)' marker.
     */
    public function testMappedDatabasesAreDataFilesNotProgramText(): void
    {
        $this->writeSelfSmaps(
            $this->smapsMapping('7f3c00123000', '7f3c01123000', '/usr/bin/frankenphp', 100)
            . $this->smapsMapping('7f3d00123000', '7f3d01123000', '/home/media/scripts/mercure.db', 70)
            . $this->smapsMapping('7f3e00123000', '7f3e01123000', '/tmp/tabularr.sqlite3 (deleted)', 30)
            . $this->smapsMapping('7f3f00123000', '7f3f01123000', '/usr/lib/libphp-zts-85.so', 50),
        );

        $totals = (new ProcessMemoryReader($this->procRoot))->selfMappingTotals();

        self::assertNotNull($totals);
        self::assertSame((100 + 50) * 1024, $totals['file_backed'], 'the binary and the library only');
        self::assertSame((70 + 30) * 1024, $totals['data_files']);
        self::assertSame(0, $totals['anonymous'], 'a data file is not anonymous memory either');

        $kinds = array_map(static fn(array $entry): string => $entry['kind'], $totals['largest']);
        self::assertSame(['file', 'data_file', 'file', 'data_file'], $kinds);
    }

    /** The diagnostic list keeps only the biggest mappings; a process has thousands. */
    public function testTheLargestListIsCappedAtFifteenAndSortedByPss(): void
    {
        $smaps = '';
        for ($i = 1; $i <= 20; $i++) {
            $startHex = sprintf('7f%010x', $i * 0x10000000);
            $endHex = sprintf('7f%010x', $i * 0x10000000 + 0x1000000);
            $smaps .= $this->smapsMapping($startHex, $endHex, '', $i);
        }
        $this->writeSelfSmaps($smaps);

        $totals = (new ProcessMemoryReader($this->procRoot))->selfMappingTotals();

        self::assertNotNull($totals);
        self::assertCount(15, $totals['largest']);
        self::assertSame(20 * 1024, $totals['largest'][0]['pss']);
        self::assertSame(6 * 1024, $totals['largest'][14]['pss'], 'the five smallest fell off the end');
    }

    public function testSupportedWhenProcSelfExists(): void
    {
        self::assertTrue($this->reader()->isSupported());
        self::assertFalse((new ProcessMemoryReader($this->procRoot . '/nope'))->isSupported());
    }

    /**
     * PSS is preferred over RSS whenever it is readable: it is the only one of the
     * two that can be summed across processes without counting shared pages twice.
     */
    public function testPssIsPreferredOverRss(): void
    {
        $this->makeProcess('1234', pssKb: 51200, rssKb: 204800);

        $reading = $this->reader()->read(1234);

        self::assertNotNull($reading);
        self::assertSame(MemoryMetric::Pss, $reading['metric']);
        self::assertSame(51200 * 1024, $reading['bytes']);
    }

    /**
     * smaps_rollup needs PTRACE_MODE_READ, so a process owned by another user is
     * readable only through status/VmRSS. That must degrade to a number, not to null.
     */
    public function testFallsBackToVmRssWhenSmapsRollupIsUnreadable(): void
    {
        $this->makeProcess('1235', pssKb: null, rssKb: 204800);

        $reading = $this->reader()->read(1235);

        self::assertNotNull($reading);
        self::assertSame(MemoryMetric::Rss, $reading['metric']);
        self::assertSame(204800 * 1024, $reading['bytes']);
    }

    /**
     * The ' kB' unit is parsed, never assumed to be pages. /proc/<pid>/statm would
     * be cheaper but reports pages, and a hard-coded 4096 understates by 4x on an
     * arm64 kernel with 16K pages. A wrong answer that still looks reasonable.
     */
    public function testKilobyteUnitIsHonored(): void
    {
        $this->makeProcess('1236', pssKb: 1, rssKb: null);

        $reading = $this->reader()->read(1236);

        self::assertNotNull($reading);
        self::assertSame(1024, $reading['bytes'], 'a 1 kB field must be 1024 bytes');
    }

    public function testUnknownOrInvalidPidReadsAsNull(): void
    {
        self::assertNull($this->reader()->read(99999));
        self::assertNull($this->reader()->read(0));
        self::assertNull($this->reader()->read(-1));
    }

    public function testReadSelfUsesTheSelfLink(): void
    {
        $this->makeProcess('self', pssKb: 8192, rssKb: 16384);

        $reading = $this->reader()->readSelf();

        self::assertNotNull($reading);
        self::assertSame(8192 * 1024, $reading['bytes']);
    }

    //
    // Discovery
    //

    /**
     * Only processes running out of *this app's* bin/ are the app's memory. A PHP
     * process serving some other project on the same box must not be folded in.
     */
    public function testDiscoveryMatchesOnlyProcessesFromTheAppBinDirectory(): void
    {
        $this->makeProcess('101', 1024, 2048, 'php -f /srv/app/bin/task-worker.php 55');
        $this->makeProcess('102', 1024, 2048, 'php -f /srv/app/bin/background-runner.php');
        $this->makeProcess('103', 1024, 2048, 'php -f /srv/other-app/bin/task-worker.php 55');
        $this->makeProcess('104', 1024, 2048, 'nginx: worker process');

        $found = $this->reader()->discoverAppProcesses('/srv/app/bin', 0);

        self::assertSame([101, 102], array_keys($found));
    }

    /** The measuring process is accounted for separately and must not be counted twice. */
    public function testDiscoveryExcludesTheMeasuringProcess(): void
    {
        $this->makeProcess('201', 1024, 2048, 'php -f /srv/app/bin/task-worker.php 7');
        $this->makeProcess('202', 1024, 2048, 'php -f /srv/app/bin/library-scan.php');

        $found = $this->reader()->discoverAppProcesses('/srv/app/bin', 201);

        self::assertSame([202], array_keys($found));
    }

    /** A trailing slash on the configured bin dir must not stop the match. */
    public function testDiscoveryToleratesATrailingSlashOnTheBinDir(): void
    {
        $this->makeProcess('301', 1024, 2048, 'php -f /srv/app/bin/background-runner.php');

        self::assertSame([301], array_keys($this->reader()->discoverAppProcesses('/srv/app/bin/', 0)));
    }

    /** Non-numeric /proc entries (`/proc/meminfo`, `/proc/net`) are not processes. */
    public function testDiscoverySkipsNonNumericProcEntries(): void
    {
        file_put_contents($this->procRoot . '/meminfo', "MemTotal: 1 kB\n");
        mkdir($this->procRoot . '/net');
        $this->makeProcess('401', 1024, 2048, 'php -f /srv/app/bin/run.php');

        self::assertSame([401], array_keys($this->reader()->discoverAppProcesses('/srv/app/bin', 0)));
    }

    public function testDiscoveryOnAnUnreadableProcRootReturnsNothing(): void
    {
        $reader = new ProcessMemoryReader($this->procRoot . '/does-not-exist');

        self::assertSame([], $reader->discoverAppProcesses('/srv/app/bin', 0));
    }

    /** cmdline is NUL-separated; the arguments must survive as separate words. */
    public function testCmdlineNulSeparatorsBecomeSpaces(): void
    {
        $this->makeProcess('501', 1024, 2048, 'php -f /srv/app/bin/task-worker.php 1234');

        $found = $this->reader()->discoverAppProcesses('/srv/app/bin', 0);

        self::assertSame('php -f /srv/app/bin/task-worker.php 1234', $found[501]);
    }

    //
    // The guards around a reading. Each one refuses BEFORE it looks
    //

    /**
     * PID 1 is a real process and must be readable: the floor is "below 1", not "1 or
     * below". Under a container this app's own supervisor is frequently pid 1, so a
     * fencepost here reads as "the main process uses no memory".
     */
    public function testPidOneIsAReadableProcess(): void
    {
        $this->makeProcess('1', pssKb: 4096, rssKb: 8192);

        self::assertSame(4096 * 1024, $this->reader()->read(1)['bytes'] ?? null);
    }

    /**
     * And the refusal is a refusal, not a lookup that happens to miss: pid 0 stays null
     * even with a directory of that name sitting in the tree. `/proc/0` never exists on
     * a real kernel, so a guard that merely fell through would read as correct forever
     * while doing the filesystem work on every bogus pid the UI passes it.
     */
    public function testABogusPidIsRefusedWithoutConsultingTheProcTree(): void
    {
        $this->makeProcess('0', pssKb: 4096, rssKb: 8192);

        self::assertNull($this->reader()->read(0));
    }

    //
    // smaps parsing. What counts as a Pss line, and what does not
    //

    /**
     * `SwapPss:` is not `Pss:`.
     *
     * Real smaps carries both per mapping, and the swapped figure is memory that is
     * explicitly NOT resident. Adding it to the total inflates every reading by
     * whatever the box has paged out, which is largest exactly when memory is tight and
     * someone is reading this panel. Only an anchored match tells them apart.
     */
    public function testASwappedPssLineIsNotCountedAsResident(): void
    {
        $this->writeSelfSmaps(
            "7f3c00123000-7f3c01123000 rw-p 00000000 00:00 0\n"
            . "Rss:                 100 kB\n"
            . "SwapPss:            9000 kB\n"
            . "Pss:                 100 kB\n",
        );

        $totals = (new ProcessMemoryReader($this->procRoot))->selfMappingTotals();

        self::assertNotNull($totals);
        self::assertSame(100 * 1024, $totals['anonymous']);
    }

    /** The address range is matched case-insensitively, as `hexdec()` reads it. */
    public function testAnUppercaseAddressRangeIsStillAMappingHeader(): void
    {
        $this->writeSelfSmaps($this->smapsMapping('7F3C00123000', '7F3C01123000', '', 64));

        $totals = (new ProcessMemoryReader($this->procRoot))->selfMappingTotals();

        self::assertNotNull($totals, 'an uppercase header was not recognized as one');
        self::assertSame(64 * 1024, $totals['anonymous']);
    }

    /**
     * A smaps where every mapping is zero is "no reading", not a process of zero bytes.
     *
     * The three totals are checked together because any one of them can legitimately be
     * zero on its own. A process with no file-backed mappings is unusual but not
     * impossible. While all three at once only ever means the file said nothing.
     */
    public function testASmapsWithNothingResidentReadsAsNoBreakdownAtAll(): void
    {
        $this->writeSelfSmaps(
            $this->smapsMapping('7f3c00123000', '7f3c01123000', '/usr/bin/frankenphp', 0)
            . $this->smapsMapping('7f3d00123000', '7f3d01123000', '/srv/media.sqlite3', 0)
            . $this->smapsMapping('7f3e00123000', '7f3e01123000', '', 0),
        );

        self::assertNull((new ProcessMemoryReader($this->procRoot))->selfMappingTotals());
    }

    /**
     * A mapping holding nothing resident is not worth a row in the diagnostic list: the
     * list is capped, and a process has hundreds of zero-Pss mappings that would crowd
     * out every mapping actually costing memory.
     */
    public function testZeroPssMappingsAreLeftOutOfTheDiagnosticList(): void
    {
        $this->writeSelfSmaps(
            $this->smapsMapping('7f3c00123000', '7f3c01123000', '', 0)
            . $this->smapsMapping('7f3d00123000', '7f3d01123000', '', 7),
        );

        $totals = (new ProcessMemoryReader($this->procRoot))->selfMappingTotals();

        self::assertNotNull($totals);
        self::assertCount(1, $totals['largest']);
        self::assertSame(7 * 1024, $totals['largest'][0]['pss']);
    }

    /**
     * A header whose range runs backwards yields a size of zero, never a negative.
     *
     * The size is a display figure beside the Pss, and a negative one would render as a
     * mapping of "-64 MB". The clamp is what keeps a malformed line from looking like
     * a discovery.
     */
    public function testAReversedAddressRangeClampsTheMappingSizeToZero(): void
    {
        $this->writeSelfSmaps($this->smapsMapping('7f3c01123000', '7f3c00123000', '', 12));

        $totals = (new ProcessMemoryReader($this->procRoot))->selfMappingTotals();

        self::assertNotNull($totals);
        self::assertSame(0, $totals['largest'][0]['size']);
    }

    /**
     * The kernel's vsyscall page carries an address above the signed 64-bit range.
     *
     * `hexdec('ffffffffff600000')` answers with a float there, and casting one emits
     * "The float ... is not representable as an int" once for each end of the range.
     * On a Linux host that reaches the browser: with display_errors on the
     * `/ui/system/memory` response stops being JSON and the topbar panel breaks, and
     * with it off the log fills at the rate the panel polls. The page is kernel-owned
     * and reports no Pss, so skipping it leaves every total where it was.
     */
    public function testTheKernelVsyscallPageIsSkippedWithoutRaisingAWarning(): void
    {
        // Captured from /proc/self/smaps on x86-64 Linux, trimmed to the fields this
        // parser reads. The vsyscall entry's own bytes are verbatim.
        $this->writeSelfSmaps(
            "5601a0e00000-5601a1400000 r-xp 00000000 fd:01 262184                     /usr/bin/frankenphp\n"
            . "Size:               6144 kB\n"
            . "Rss:                4096 kB\n"
            . "Pss:                2048 kB\n"
            . "7f3c00000000-7f3c04000000 rw-p 00000000 00:00 0 \n"
            . "Size:              65536 kB\n"
            . "Rss:               33000 kB\n"
            . "Pss:               33000 kB\n"
            . "ffffffffff600000-ffffffffff601000 r-xp 00000000 00:00 0                  [vsyscall]\n"
            . "Size:                  4 kB\n"
            . "Rss:                   0 kB\n"
            . "Pss:                   0 kB\n",
        );

        $diagnostics = [];
        set_error_handler(static function (int $severity, string $message) use (&$diagnostics): bool {
            $diagnostics[] = $message;

            return true;
        });

        try {
            $totals = (new ProcessMemoryReader($this->procRoot))->selfMappingTotals();
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $diagnostics, 'reading smaps raised a PHP diagnostic');
        self::assertNotNull($totals);
        self::assertSame(2048 * 1024, $totals['file_backed']);
        self::assertSame(33000 * 1024, $totals['anonymous']);
        self::assertCount(2, $totals['largest'], 'the vsyscall page holds nothing resident');
    }

    /**
     * The data-file extensions are matched case-insensitively.
     *
     * The distinction they draw is between mapped program text, which the app neither
     * allocated nor can release. And a mapped database, which it can; a `.SQLITE3` on
     * a case-insensitive mount landing in the program row understates the part of the
     * process that is actually the app's to manage.
     */
    public function testAnUppercaseDatabaseExtensionIsStillAMappedDataFile(): void
    {
        $this->writeSelfSmaps(
            $this->smapsMapping('7f3d00123000', '7f3d01123000', '/srv/TABULARR.SQLITE3', 70),
        );

        $totals = (new ProcessMemoryReader($this->procRoot))->selfMappingTotals();

        self::assertNotNull($totals);
        self::assertSame(70 * 1024, $totals['data_files']);
        self::assertSame(0, $totals['file_backed']);
    }

    /**
     * Discovery skips the measuring process and keeps going.
     *
     * The excluded pid sorts first here on purpose: `scandir` returns the tree in name
     * order, so a `break` where a `continue` belongs would drop every app process whose
     * pid happens to be larger than this one's, which is most of them, since the web
     * process starts before the workers it launches.
     */
    public function testDiscoveryContinuesPastTheExcludedProcessToOnesBehindIt(): void
    {
        $this->makeProcess('100', 1024, 2048, 'php -f /srv/app/bin/index.php');
        $this->makeProcess('200', 1024, 2048, 'php -f /srv/app/bin/task-worker.php');

        self::assertSame([200], array_keys($this->reader()->discoverAppProcesses('/srv/app/bin', 100)));
    }


    /**
     * Where no `/proc` answers, the physical footprint that a Mac gives is the reading, for this
     * process and for another, and a process it refuses stays unknown.
     */
    public function testAFootprintIsReadWhereNoProcAnswers(): void
    {
        $self = getmypid();
        $asked = [];
        $reader = new ProcessMemoryReader('/nonexistent', static function (int $pid) use (&$asked, $self): ?int {
            $asked[] = $pid;

            return [$self => 98 * 1048576, 4242 => 171 * 1048576][$pid] ?? null;
        });

        self::assertSame(['bytes' => 98 * 1048576, 'metric' => MemoryMetric::Footprint], $reader->readSelf());
        self::assertSame(['bytes' => 171 * 1048576, 'metric' => MemoryMetric::Footprint], $reader->read(4242));
        self::assertNull($reader->read(1), 'Another account\'s process is refused, so its memory is unknown.');
        self::assertNull($reader->read(0));
        self::assertSame([$self, 4242, 1], $asked, 'No process has the ID 0, so it is never asked about.');
        self::assertFalse($reader->isSupported(), 'The processes themselves are still listed by a command.');
    }

    /** A reader pointed at a tree of its own never reads the machine it runs on. */
    public function testAFixtureTreeNeverReadsTheHostsFootprint(): void
    {
        self::assertNull((new ProcessMemoryReader('/nonexistent'))->readSelf());
    }
}
