<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\MemoryComponent;
use App\Core\Diagnostics\MemoryComponentKind;
use App\Core\Diagnostics\MemoryComposition;
use App\Core\Diagnostics\MemoryCompositionProbe;
use App\Core\Diagnostics\MemoryMetric;
use App\Core\Diagnostics\OpcacheStatusSource;
use App\Core\Diagnostics\ProcessMemory;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\ProcessRole;
use App\Core\Diagnostics\SqlitePageCacheReporter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The breakdown that turns a 674 MB idle process into a list with owners.
 *
 * The distinction these tests exist to protect is measured-vs-ceiling: SQLite's page
 * cache is the app's single largest configurable allocation and the only way to see
 * it is `PRAGMA cache_size`, which is a LIMIT. Presenting it as usage would have
 * someone hunting a leak in a cache that is merely allowed to grow.
 */
final class MemoryCompositionProbeTest extends TestCase
{
    use CreatesTemporaryDirectories;
    public function testZeroMappingCategoriesDoNotProduceMeasuredRows(): void
    {
        $composition = $this->probe(null, smaps: $this->goMapping(10))->compose($this->webProcess());
        $labels = array_map(static fn(MemoryComponent $component): string => $component->label, $composition->components);

        self::assertNotContains('Memory-mapped data files', $labels);
        self::assertNotContains('Program + shared libraries', $labels);
    }

    public function testMissingOpcacheFieldsAndNegativeWasteDoNotInventReservedMemory(): void
    {
        foreach ([[], ['wasted_memory' => -2], ['free_memory' => 5, 'wasted_memory' => -2]] as $usage) {
            $composition = $this->probe(null, summary: ['memory_usage' => $usage])->compose($this->webProcess());
            $reserved = array_values(array_filter(
                $composition->components,
                static fn(MemoryComponent $component): bool => $component->label === 'OPcache (reserved, unused)',
            ));

            if (($usage['free_memory'] ?? 0) > 0) {
                self::assertCount(1, $reserved);
                self::assertSame(5, $reserved[0]->bytes);
                continue;
            }

            self::assertSame([], $reserved);
        }
    }

    public function testMissingScriptSizesContributeNoCompiledMemory(): void
    {
        $composition = $this->probe(
            null,
            summary: ['memory_usage' => []],
            withScripts: ['scripts' => [['memory_consumption' => 7], [], ['memory_consumption' => -5]]],
        )->compose($this->webProcess());
        $compiled = array_values(array_filter(
            $composition->components,
            static fn(MemoryComponent $component): bool => $component->label === 'OPcache (compiled scripts)',
        ));

        self::assertCount(1, $compiled);
        self::assertSame(7, $compiled[0]->bytes);
    }

    private const int PROCESS_BYTES = 680_000_000;

    private string $procRoot;

    /**
     * The total of the made-up web process, {@see self::PROCESS_BYTES} above twice the most this
     * test process has held. The composition measures this process's own PHP heap, and a test
     * process that ran many tests before this one can hold more than 680 MB, which left the
     * remainder at 0 and failed the tests beside other work while they passed alone.
     */
    private int $processBytes;

    protected function setUp(): void
    {
        $this->procRoot = $this->createTemporaryDirectory('proc-composition');
        $this->processBytes = self::PROCESS_BYTES + 2 * memory_get_peak_usage(true);
    }

    protected function tearDown(): void
    {
        $smaps = $this->procRoot . '/self/smaps';
    }

    private function webProcess(?int $bytes = null): ProcessMemory
    {
        return new ProcessMemory(1814627, ProcessRole::Web, '', $bytes ?? $this->processBytes, MemoryMetric::Pss, 268435456);
    }

    /**
     * @param array<string, mixed>|null $summary
     * @param array<string, mixed>|null $withScripts
     */
    private function probe(
        ?int   $ceilingBytes,
        string $label = 'tabularr.db',
        ?array $summary = null,
        ?array $withScripts = null,
        ?string $smaps = null,
    ): MemoryCompositionProbe {
        $reporter = self::createStub(SqlitePageCacheReporter::class);
        $reporter->method('pageCacheCeilingBytes')->willReturn($ceilingBytes);
        $reporter->method('pageCacheLabel')->willReturn($label);

        $opcache = self::createStub(OpcacheStatusSource::class);
        $opcache->method('summary')->willReturn($summary);
        $opcache->method('withScripts')->willReturn($withScripts);

        return new MemoryCompositionProbe($reporter, $opcache, $this->reader($smaps));
    }

    /**
     * A reader over a fixture /proc. With no smaps content it points at an empty root,
     * which is the Windows/unreadable case. The probe must still compose.
     */
    private function reader(?string $smaps): ProcessMemoryReader
    {
        if ($smaps === null) {
            return new ProcessMemoryReader($this->procRoot . '/absent');
        }

        $selfDir = $this->procRoot . '/self';
        if (!is_dir($selfDir)) {
            mkdir($selfDir, 0777, true);
        }
        file_put_contents($selfDir . '/smaps', $smaps);

        return new ProcessMemoryReader($this->procRoot);
    }

    /**
     * One smaps mapping. A real entry carries ~20 fields; the parser only needs the
     * header (for the backing path and the address range) and Pss, and pinning that
     * keeps the fixture honest about the fact that the other fields must be skipped,
     * not summed. The default address sits in the glibc mmap region. Where ordinary
     * C allocations live. So a fixture is only ever Go-classified on purpose.
     */
    private function mapping(
        string $path,
        int $pssKb,
        string $startHex = '7f3c00123000',
        string $endHex = '7f3c01123000',
    ): string {
        return "{$startHex}-{$endHex} r-xp 00000000 08:01 4213326                   {$path}\n"
            . "Size:               4096 kB\n"
            . "Rss:                {$pssKb} kB\n"
            . "Pss:                {$pssKb} kB\n"
            . "Private_Dirty:         0 kB\n";
    }

    /** An anonymous mapping at the Go allocator's signature address. */
    private function goMapping(int $pssKb): string
    {
        return $this->mapping('', $pssKb, 'c000000000', 'c004000000');
    }

    /**
     * A ceiling must never be counted as consumption. If it were subtracted, a 390 MB
     * cache limit against a 680 MB process would swallow more than half the total and
     * report an unattributed remainder far smaller than the memory really unaccounted
     * for. Hiding the thing the breakdown exists to surface.
     */
    public function testSqliteCeilingIsNotSubtractedFromTheProcessTotal(): void
    {
        $ceiling = 409_600_000;
        $withCeiling = $this->probe($ceiling)->compose($this->webProcess());

        // One composition, compared with itself. Two compose() calls read the PHP heap
        // twice, and memory_get_usage(true) moves in 2 MB segments between them.
        $measuredTotal = 0;
        foreach ($withCeiling->measured() as $component) {
            $measuredTotal += $component->bytes;
        }

        $remainder = $withCeiling->remainder();
        self::assertNotNull($remainder);
        self::assertCount(1, $withCeiling->ceilings());
        self::assertSame(
            $this->processBytes - $measuredTotal,
            $remainder->bytes,
            'declaring a page-cache ceiling must not change the measured remainder',
        );
        self::assertGreaterThan(
            max(0, $this->processBytes - $measuredTotal - $ceiling),
            $remainder->bytes,
            'the remainder must not have had the ceiling taken out of it',
        );
    }

    public function testSqliteCeilingIsReportedAsACeilingAndNamesTheDatabase(): void
    {
        $composition = $this->probe(409_600_000, 'tabularr.db')->compose($this->webProcess());

        $ceilings = $composition->ceilings();
        self::assertCount(1, $ceilings);
        self::assertSame(MemoryComponentKind::Ceiling, $ceilings[0]->kind);
        self::assertSame(409_600_000, $ceilings[0]->bytes);
        self::assertStringContainsString('tabularr.db', $ceilings[0]->label);
        self::assertStringContainsString('its own connection', $ceilings[0]->note);
    }

    /** A connection that cannot report a ceiling contributes no row at all. */
    public function testNoCeilingRowWhenTheConnectionCannotReportOne(): void
    {
        self::assertSame([], $this->probe(null)->compose($this->webProcess())->ceilings());
        self::assertSame([], $this->probe(0)->compose($this->webProcess())->ceilings());
    }

    /**
     * The remainder is the whole point: it is where SQLite's real page-cache usage and
     * the Go runtime live, neither of which any PHP API will report.
     */
    public function testRemainderIsTheProcessTotalMinusEverythingMeasured(): void
    {
        $composition = $this->probe(409_600_000)->compose($this->webProcess());

        $measuredTotal = 0;
        foreach ($composition->measured() as $component) {
            $measuredTotal += $component->bytes;
        }

        $remainder = $composition->remainder();
        self::assertNotNull($remainder);
        self::assertSame($this->processBytes - $measuredTotal, $remainder->bytes);
        self::assertSame(MemoryComponentKind::Remainder, $remainder->kind);
    }

    /**
     * A process smaller than what we attributed (possible if the arena grew between the
     * /proc read and this call) must clamp at zero rather than render a negative slice.
     */
    public function testRemainderNeverGoesNegative(): void
    {
        $composition = $this->probe(null)->compose($this->webProcess(1));

        self::assertSame(0, $composition->remainder()?->bytes);
    }

    /** The remainder is a residue, so it belongs last no matter how large it is. */
    public function testRemainderIsAlwaysTheLastRow(): void
    {
        $composition = $this->probe(409_600_000)->compose($this->webProcess());

        $last = $composition->components[count($composition->components) - 1];
        self::assertSame(MemoryComponentKind::Remainder, $last->kind);
    }

    /** Measured slices are ordered largest-first so the biggest cost reads first. */
    public function testMeasuredComponentsAreOrderedLargestFirst(): void
    {
        $composition = $this->probe(409_600_000)->compose($this->webProcess());

        // Everything except the trailing remainder participates in the sort.
        $sortable = array_slice($composition->components, 0, -1);
        $sizes = array_map(static fn($c): int => $c->bytes, $sortable);
        $sorted = $sizes;
        rsort($sorted);

        self::assertSame($sorted, $sizes);
    }

    /**
     * The PHP arena is per-thread and every FrankenPHP worker has its own, so the row
     * has to say so. Read as a process-wide figure it understates by the worker count.
     */
    public function testPhpHeapRowDeclaresThatItIsPerThread(): void
    {
        $composition = $this->probe(null)->compose($this->webProcess());

        $heap = null;
        foreach ($composition->components as $component) {
            if (str_contains($component->label, 'PHP heap')) {
                $heap = $component;
            }
        }

        self::assertNotNull($heap);
        self::assertStringContainsString('worker thread', $heap->label);
        self::assertStringContainsString('worker thread', $heap->note);
    }

    //
    // OPcache. The payload shapes a production server actually returns.
    //

    /**
     * A production server (PHP 8.5 ZTS under FrankenPHP) reports a NEGATIVE `used_memory`,
     * roughly -(free + wasted). It rendered as "0 B / -12.9%" and, worse, a negative
     * addend shrank the attributed total. Inflating the unattributed remainder by
     * 116 MB of pure fiction. No component may ever be negative.
     */
    public function testNegativeOpcacheUsedMemoryIsNotEmittedAsAComponent(): void
    {
        $composition = $this->probe(null, summary: [
            'memory_usage' => [
                'used_memory'   => -122_453_000,
                'free_memory'   => 122_453_000,
                'wasted_memory' => 0,
            ],
        ])->compose($this->webProcess());

        foreach ($composition->components as $component) {
            self::assertGreaterThanOrEqual(0, $component->bytes, $component->label . ' is negative');
        }
        self::assertSame(
            [],
            array_filter($composition->components, static fn($c): bool => str_contains($c->label, 'compiled scripts')),
            'an unusable used_memory must produce no compiled-scripts row at all',
        );
    }

    /**
     * With the summary figure unusable, the per-script table is the fallback. That is
     * the only way to say anything true about opcache on the affected build.
     */
    public function testUnusableUsedMemoryFallsBackToSummingTheScriptTable(): void
    {
        $composition = $this->probe(
            null,
            summary: ['memory_usage' => ['used_memory' => -1, 'free_memory' => 1_000_000, 'wasted_memory' => 0]],
            withScripts: ['scripts' => [
                ['memory_consumption' => 4_000_000],
                ['memory_consumption' => 6_000_000],
            ]],
        )->compose($this->webProcess());

        $compiled = null;
        foreach ($composition->components as $component) {
            if (str_contains($component->label, 'compiled scripts')) {
                $compiled = $component;
            }
        }

        self::assertNotNull($compiled);
        self::assertSame(10_000_000, $compiled->bytes);
        self::assertSame(MemoryComponentKind::Measured, $compiled->kind);
    }

    /**
     * Reserved-but-unfilled opcache SHM is a CEILING, not usage: Linux makes a page
     * resident only once it is touched. Counting it as measured subtracted up to
     * opcache.memory_consumption from the remainder for memory that was never paged in.
     */
    public function testReservedOpcacheMemoryIsACeilingAndIsNotSubtracted(): void
    {
        $summary = ['memory_usage' => ['used_memory' => 9_000_000, 'free_memory' => 120_000_000, 'wasted_memory' => 0]];

        $composition = $this->probe(null, summary: $summary)->compose($this->webProcess());

        $reserved = null;
        foreach ($composition->components as $component) {
            if (str_contains($component->label, 'reserved')) {
                $reserved = $component;
            }
        }
        self::assertNotNull($reserved);
        self::assertSame(MemoryComponentKind::Ceiling, $reserved->kind);

        // 120 MB of reserved SHM must not have come out of the remainder.
        $withoutReserved = $this->probe(null, summary: [
            'memory_usage' => ['used_memory' => 9_000_000, 'free_memory' => 0, 'wasted_memory' => 0],
        ])->compose($this->webProcess());

        self::assertEqualsWithDelta(
            $withoutReserved->remainder()?->bytes,
            $composition->remainder()?->bytes,
            1_000_000,
        );
    }


    /**
     * One byte IS a reading; zero is not.
     *
     * The floor exists because the affected build reports a negative figure, and the
     * boundary between "unusable" and "usable" has to sit at the first positive value.
     * a floor one step higher would send a perfectly good summary down the far more
     * expensive script-table path on every request of a worker's life.
     */
    public function testAUsedMemoryOfOneByteIsAReadingAndNotAFallback(): void
    {
        $composition = $this->probe(
            null,
            summary: ['memory_usage' => ['used_memory' => 1, 'free_memory' => 0, 'wasted_memory' => 0]],
            withScripts: ['scripts' => [['memory_consumption' => 9_000_000]]],
        )->compose($this->webProcess());

        self::assertSame(1, $this->componentBytes($composition, 'compiled scripts'));
    }

    /**
     * A summary with no `used_memory` key at all takes the same fallback a negative one
     * does. The default is 0. "nothing was said". And a default of any other number
     * would emit a fabricated component rather than going to look.
     */
    public function testASummaryMissingUsedMemoryFallsBackToTheScriptTable(): void
    {
        $composition = $this->probe(
            null,
            summary: ['memory_usage' => ['free_memory' => 0, 'wasted_memory' => 0]],
            withScripts: ['scripts' => [['memory_consumption' => 7_000_000]]],
        )->compose($this->webProcess());

        self::assertSame(7_000_000, $this->componentBytes($composition, 'compiled scripts'));
    }

    /**
     * Reserved SHM is free PLUS wasted, and each is clamped at zero on its own.
     *
     * They are two different unfilled things. Never allocated, and allocated then
     * abandoned. And both are equally unpaid-for until touched. Subtracting one from
     * the other, or letting the same negative figure that breaks `used_memory` through,
     * understates the ceiling row and moves the difference into the remainder, which is
     * the one number on this panel someone acts on.
     */
    public function testReservedIsFreePlusWastedWithEachClampedAtZero(): void
    {
        $composition = $this->probe(null, summary: [
            'memory_usage' => ['used_memory' => 9_000_000, 'free_memory' => 100_000_000, 'wasted_memory' => 20_000_000],
        ])->compose($this->webProcess());

        self::assertSame(120_000_000, $this->componentBytes($composition, 'reserved'));

        $negativeFree = $this->probe(null, summary: [
            'memory_usage' => ['used_memory' => 9_000_000, 'free_memory' => -100_000_000, 'wasted_memory' => 20_000_000],
        ])->compose($this->webProcess());

        self::assertSame(20_000_000, $this->componentBytes($negativeFree, 'reserved'));
    }

    /** A fully-filled cache reserves nothing, and a zero-byte ceiling row is not a row. */
    public function testNothingReservedProducesNoCeilingRow(): void
    {
        $composition = $this->probe(null, summary: [
            'memory_usage' => ['used_memory' => 9_000_000, 'free_memory' => 0, 'wasted_memory' => 0],
        ])->compose($this->webProcess());

        self::assertNull($this->component($composition, 'reserved'));
    }

    /**
     * Interned strings are a row only when opcache reported the block at all. The key is
     * absent on a build with interning disabled, and inventing a zero-byte row there
     * would put a line on the panel for a feature the install does not have.
     */
    public function testInternedStringsAreOnlyAComponentWhenOpcacheReportsThem(): void
    {
        $without = $this->probe(null, summary: [
            'memory_usage' => ['used_memory' => 9_000_000, 'free_memory' => 0, 'wasted_memory' => 0],
        ])->compose($this->webProcess());

        self::assertNull($this->component($without, 'interned'));

        $with = $this->probe(null, summary: [
            'memory_usage' => ['used_memory' => 9_000_000, 'free_memory' => 0, 'wasted_memory' => 0],
            'interned_strings_usage' => ['used_memory' => 3_000_000],
        ])->compose($this->webProcess());

        self::assertSame(3_000_000, $this->componentBytes($with, 'interned'));
    }

    /**
     * An interned-strings block that reports no `used_memory` is a row of zero bytes,
     * not one of some assumed size. The block's presence is what says the feature is on;
     * its figure is the only thing that says how much it costs.
     */
    public function testAnInternedStringsBlockWithNoFigureIsZeroBytes(): void
    {
        $composition = $this->probe(null, summary: [
            'memory_usage' => ['used_memory' => 9_000_000, 'free_memory' => 0, 'wasted_memory' => 0],
            'interned_strings_usage' => ['buffer_size' => 8_000_000],
        ])->compose($this->webProcess());

        self::assertSame(0, $this->componentBytes($composition, 'interned'));
    }

    /**
     * The script-table fallback answers zero when the table is not there to sum.
     *
     * `withScripts()` can come back null (opcache off, `restrict_api`) or as a status
     * array with no `scripts` key at all, and both are "no answer" rather than an answer
     * of none. A non-zero floor here would put a phantom compiled-scripts row on every
     * install with the affected build and no readable table.
     */
    public function testAnAbsentScriptTableSumsToNothingRatherThanAFloor(): void
    {
        $noScriptsKey = $this->probe(
            null,
            summary: ['memory_usage' => ['used_memory' => -1, 'free_memory' => 0, 'wasted_memory' => 0]],
            withScripts: ['memory_usage' => ['used_memory' => 5]],
        )->compose($this->webProcess());

        self::assertNull($this->component($noScriptsKey, 'compiled scripts'));

        $noStatus = $this->probe(
            null,
            summary: ['memory_usage' => ['used_memory' => -1, 'free_memory' => 0, 'wasted_memory' => 0]],
            withScripts: null,
        )->compose($this->webProcess());

        self::assertNull($this->component($noStatus, 'compiled scripts'));
    }

    /**
     * A script whose reported consumption is negative contributes nothing rather than
     * eating its neighbors' bytes. The same build that reports a negative summary is
     * the one whose table this is read from.
     */
    public function testANegativeScriptEntryDoesNotReduceTheTotal(): void
    {
        $composition = $this->probe(
            null,
            summary: ['memory_usage' => ['used_memory' => -1, 'free_memory' => 0, 'wasted_memory' => 0]],
            withScripts: ['scripts' => [
                ['memory_consumption' => 4_000_000],
                ['memory_consumption' => -3_000_000],
                'not an entry at all',
            ]],
        )->compose($this->webProcess());

        self::assertSame(4_000_000, $this->componentBytes($composition, 'compiled scripts'));
    }

    /** The first component whose label contains $needle, or null. */
    private function component(MemoryComposition $composition, string $needle): ?MemoryComponent
    {
        foreach ($composition->components as $component) {
            if (str_contains($component->label, $needle)) {
                return $component;
            }
        }

        return null;
    }

    private function componentBytes(MemoryComposition $composition, string $needle): ?int
    {
        return $this->component($composition, $needle)?->bytes;
    }

    /** Opcache off (CLI, or restrict_api) simply contributes no rows. */
    public function testNoOpcacheStatusYieldsNoOpcacheRows(): void
    {
        $composition = $this->probe(null, summary: null)->compose($this->webProcess());

        foreach ($composition->components as $component) {
            self::assertStringNotContainsString('OPcache', $component->label);
        }
    }

    //
    // smaps. Splitting the remainder into program text vs anonymous memory.
    //

    /**
     * Live production ran a 589 MB web process whose remainder was 562 MB: everything
     * PHP can introspect accounted for under 5% of it. smaps is the only way further,
     * and the first question it answers is how much of that is just the binary.
     */
    public function testProgramTextIsAttributedFromSmapsAndLeavesTheRemainder(): void
    {
        $smaps = $this->mapping('/usr/local/bin/frankenphp', 200_000)
            . $this->mapping('/usr/lib/libc.so.6', 2_000)
            . $this->mapping('', 300_000);

        $composition = $this->probe(null, smaps: $smaps)->compose($this->webProcess());

        $program = null;
        foreach ($composition->components as $component) {
            if (str_contains($component->label, 'Program + shared libraries')) {
                $program = $component;
            }
        }

        self::assertNotNull($program);
        self::assertSame(202_000 * 1024, $program->bytes, 'the two file-backed mappings, and only those');
        self::assertSame(MemoryComponentKind::Measured, $program->kind);

        // Read one composition because the PHP heap can grow between two calls.
        $otherMeasured = 0;
        foreach ($composition->measured() as $component) {
            if ($component !== $program) {
                $otherMeasured += $component->bytes;
            }
        }

        $remainder = $composition->remainder();
        self::assertNotNull($remainder);
        self::assertSame($this->processBytes - $otherMeasured - $program->bytes, $remainder->bytes);
    }

    /**
     * Anonymous mappings name no file, but several pseudo-files do. And OPcache's SHM
     * is one of them. Counting `/dev/zero` or `/SYSV…` as program text would attribute
     * shared memory twice: once here and once in the OPcache rows.
     */
    public function testSharedMemoryPseudoFilesAreNotCountedAsProgramText(): void
    {
        $smaps = $this->mapping('/usr/local/bin/frankenphp', 100_000)
            . $this->mapping('/dev/zero (deleted)', 50_000)
            . $this->mapping('/SYSV00000000', 40_000)
            . $this->mapping('/memfd:opcache', 30_000)
            . $this->mapping('[heap]', 10_000);

        $composition = $this->probe(null, smaps: $smaps)->compose($this->webProcess());

        $program = null;
        foreach ($composition->components as $component) {
            if (str_contains($component->label, 'Program + shared libraries')) {
                $program = $component;
            }
        }

        self::assertNotNull($program);
        self::assertSame(100_000 * 1024, $program->bytes, 'only the real file on disk');
    }

    /** Once program text is out, the residue is strictly anonymous. And must say so. */
    public function testTheRemainderIsRelabeledWhenSmapsIsAvailable(): void
    {
        $withSmaps = $this->probe(null, smaps: $this->mapping('/usr/local/bin/frankenphp', 1_000))
            ->compose($this->webProcess());
        self::assertStringContainsString('anonymous', (string) $withSmaps->remainder()?->label);
        self::assertStringContainsString('Program + shared libraries', (string) $withSmaps->remainder()?->note);

        $withoutSmaps = $this->probe(null)->compose($this->webProcess());
        self::assertSame('Unattributed', $withoutSmaps->remainder()?->label);
    }

    /**
     * The finding that forced this: a fresh install with an EMPTY database still idled
     * at ~300 MB of anonymous memory, and nothing could say whether that was the app
     * or the web server it is embedded in. The Go runtime heap is the embedded server
     *. It deserves its own measured row, taken out of the remainder like any other
     * measured slice.
     */
    public function testGoHeapIsItsOwnMeasuredRowAndComesOutOfTheRemainder(): void
    {
        $smaps = $this->mapping('/usr/local/bin/frankenphp', 50_000)
            . $this->goMapping(150_000)
            . $this->mapping('', 90_000);

        $composition = $this->probe(null, smaps: $smaps)->compose($this->webProcess());

        $go = null;
        foreach ($composition->components as $component) {
            if (str_contains($component->label, 'Go runtime heap')) {
                $go = $component;
            }
        }

        self::assertNotNull($go);
        self::assertSame(150_000 * 1024, $go->bytes, 'only the mapping at the Go address signature');
        self::assertSame(MemoryComponentKind::Measured, $go->kind);
        self::assertStringContainsString('GOMEMLIMIT', $go->note, 'the row must name its actual bound');

        // Measured, so it comes out of the remainder along with program text.
        $baseline = $this->probe(null)->compose($this->webProcess())->remainder();
        $actual = $composition->remainder();
        self::assertNotNull($baseline);
        self::assertNotNull($actual);
        self::assertEqualsWithDelta($baseline->bytes - (50_000 + 150_000) * 1024, $actual->bytes, 1_000_000);

        // And the remainder must stop claiming to contain what now has its own row.
        self::assertStringContainsString('no longer counted here', $actual->note);
        self::assertStringContainsString('Go runtime', $actual->note);
    }

    /**
     * The signature is an address range, not "any anonymous mapping": ordinary malloc
     * memory in the C mmap region must never be presented as the Go runtime, or the
     * row would absorb the very thing the remainder exists to expose.
     */
    public function testAnonymousMemoryOutsideTheGoAddressRangeIsNotCalledGo(): void
    {
        $smaps = $this->mapping('/usr/local/bin/frankenphp', 50_000)
            . $this->mapping('', 300_000)
            . $this->mapping('', 40_000, '7f3c00000000', '7f3c04000000');

        $composition = $this->probe(null, smaps: $smaps)->compose($this->webProcess());

        foreach ($composition->components as $component) {
            self::assertStringNotContainsString('Go runtime heap', $component->label);
        }
    }

    /**
     * The diagnostics are the remote-shell substitute: which individual mappings are
     * big, and what shape they are. Classified sizes only. The JSON endpoint that
     * serves them is unauthenticated, so addresses must never leave the reader.
     */
    public function testMappingDiagnosticsExposeSharedMemoryAndTheLargestMappings(): void
    {
        $smaps = $this->mapping('/usr/local/bin/frankenphp', 100_000)
            . $this->mapping('/dev/zero (deleted)', 40_000)
            . $this->goMapping(30_000)
            . $this->mapping('/SYSV00000000', 20_000)
            . $this->mapping('[heap]', 10_000)
            . $this->mapping('', 5_000);

        $composition = $this->probe(null, smaps: $smaps)->compose($this->webProcess());

        $diagnostics = $composition->mappings;
        self::assertNotNull($diagnostics);
        self::assertSame((40_000 + 20_000) * 1024, $diagnostics->sharedMemoryBytes, 'the two pseudo-file segments');

        $kinds = array_map(static fn(array $entry): string => $entry['kind'], $diagnostics->largest);
        self::assertSame(
            ['file', 'shared_memory', 'go_heap', 'shared_memory', 'heap', 'anonymous'],
            $kinds,
            'classified, and ordered largest-PSS-first',
        );
        self::assertSame('frankenphp', $diagnostics->largest[0]['file'], 'basename only, never the full path');
        self::assertSame(100_000 * 1024, $diagnostics->largest[0]['pss']);
        foreach ($diagnostics->largest as $entry) {
            self::assertArrayNotHasKey('start', $entry);
            self::assertArrayNotHasKey('address', $entry);
        }

        self::assertNull(
            $this->probe(null)->compose($this->webProcess())->mappings,
            'no smaps, no diagnostics — never an empty fabricated list',
        );
    }

    /**
     * A mapped database must come out of the Program row AND get its own: the two are
     * opposites. Program text is the unreleasable floor, mapped data is reclaimable
     * clean pages. Lumped together, the floor reads 47 MB higher than it is and the
     * one slice the user can prune (the Mercure Bolt store) stays invisible.
     */
    public function testMappedDataFilesGetTheirOwnRowInsteadOfInflatingTheProgramFloor(): void
    {
        $smaps = $this->mapping('/usr/local/bin/frankenphp', 60_000)
            . $this->mapping('/home/media/scripts/mercure.db', 47_000, '7f3d00123000', '7f3d01123000');

        $composition = $this->probe(null, smaps: $smaps)->compose($this->webProcess());

        $byLabel = [];
        foreach ($composition->components as $component) {
            $byLabel[$component->label] = $component;
        }

        self::assertArrayHasKey('Memory-mapped data files', $byLabel);
        self::assertSame(47_000 * 1024, $byLabel['Memory-mapped data files']->bytes);
        self::assertSame(MemoryComponentKind::Measured, $byLabel['Memory-mapped data files']->kind);
        self::assertStringContainsString('pruning the file', $byLabel['Memory-mapped data files']->note);

        self::assertArrayHasKey('Program + shared libraries', $byLabel);
        self::assertSame(60_000 * 1024, $byLabel['Program + shared libraries']->bytes, 'the data file must not be in the floor');
    }

    /** No /proc (Windows) simply contributes no row. The rest of the panel is unaffected. */
    public function testNoSmapsYieldsNoProgramRow(): void
    {
        $composition = $this->probe(null)->compose($this->webProcess());

        foreach ($composition->components as $component) {
            self::assertStringNotContainsString('Program + shared libraries', $component->label);
        }
    }

    public function testEveryComponentReportsItsShareOfTheProcess(): void
    {
        $composition = $this->probe(null)->compose($this->webProcess(1000));
        $component = $composition->components[0];

        self::assertSame(
            round($component->bytes / 1000 * 100, 1),
            $component->percentOf(1000),
        );
        self::assertSame(0.0, $component->percentOf(0), 'a zero-byte process must not divide by zero');
    }
}
