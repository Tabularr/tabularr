<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\AllocatorTrimGap;
use App\Core\Diagnostics\MemoryMetric;
use App\Core\Diagnostics\MemoryReclaimResult;
use PHPUnit\Framework\TestCase;

/**
 * What the reclaim reading MEANS, which is the part of this class that can be wrong
 * without anything looking wrong.
 *
 * The numbers alone do not decide it: on a production server `PRAGMA shrink_memory`
 * frees pages into glibc's per-thread arenas and the process does not shrink at all,
 * so "0 B released" meant two opposite things depending on whether `malloc_trim(0)`
 * had run. `note()` picks between those readings, and every input to that choice.
 * the both-null guard, the measured guard, and the tenth-of-the-total threshold. Was
 * free to move before these cases existed.
 */
final class MemoryReclaimResultTest extends TestCase
{
    /**
     * A half-measured reading is not measured. The guard reads BOTH ends because a
     * process total can be read before the release and not after (a worker that exits
     * mid-action), and treating the missing end as zero reports the entire process as
     * freed.
     */
    public function testAReadingWithOnlyABeforeSideIsNotMeasured(): void
    {
        $reading = $this->reading(beforeBytes: 1_000_000, afterBytes: null);

        self::assertFalse($reading->wasMeasured());
        self::assertSame(0, $reading->freedBytes(), 'the missing end must not read as zero bytes resident');
        self::assertStringContainsString('could not be read', $reading->note());
    }

    /** And the mirror image, so neither end alone is enough. */
    public function testAReadingWithOnlyAnAfterSideIsNotMeasured(): void
    {
        $reading = $this->reading(beforeBytes: null, afterBytes: 1_000_000);

        self::assertFalse($reading->wasMeasured());
        self::assertSame(0, $reading->freedBytes());
    }

    public function testBothEndsPresentIsMeasured(): void
    {
        self::assertTrue($this->reading(beforeBytes: 100, afterBytes: 90)->wasMeasured());
    }

    /**
     * A process that GREW across the release reports zero freed, not a negative.
     *
     * The reading is of a live process under FrankenPHP worker mode: another thread
     * serving a request mid-measurement can outweigh what the release handed back.
     */
    public function testAProcessThatGrewAcrossTheReleaseFreedZeroRatherThanANegative(): void
    {
        self::assertSame(0, $this->reading(beforeBytes: 90, afterBytes: 100)->freedBytes());
    }

    /**
     * Releasing a tenth of the process or more is the "it worked" reading.
     *
     * 10 MB freed from a 100 MB process is exactly a tenth, and the boundary is
     * inclusive. A threshold written `>` instead of `>=` puts the exact tenth in the
     * "barely shrank" arm, which reads to the operator as a failed action.
     */
    public function testFreeingExactlyATenthOfTheProcessReadsAsARealRelease(): void
    {
        $reading = $this->reading(beforeBytes: 100_000_000, afterBytes: 90_000_000);

        self::assertStringContainsString('has it back', $reading->note());
    }

    /**
     * Just under a tenth is the other reading, and the pair pins the divisor: 10 MB of
     * a 105 MB process is 9.5%, which a threshold scaled to an eleventh would admit and
     * a ninth would not.
     */
    public function testFreeingJustUnderATenthReadsAsLittleToGiveBack(): void
    {
        $reading = $this->reading(beforeBytes: 105_000_000, afterBytes: 95_000_000, allocatorTrimmed: true);

        self::assertStringContainsString('barely shrank', $reading->note());
    }

    /**
     * SQLite refusing the pragma outranks the arithmetic entirely: whatever the totals
     * did, it was not this action, and saying otherwise credits the button for ordinary
     * request traffic.
     */
    public function testARefusedPragmaIsReportedRegardlessOfHowMuchTheProcessShrank(): void
    {
        $reading = $this->reading(
            beforeBytes: 100_000_000,
            afterBytes: 10_000_000,
            sqliteReleased: false,
        );

        self::assertStringContainsString('refused PRAGMA shrink_memory', $reading->note());
    }

    /**
     * A small figure with no trim available is the FFI story, not the "little cached"
     * one. The pages were freed and are stuck in the allocator's arenas, which is a
     * fixable configuration rather than a nothing-to-do.
     */
    public function testASmallReleaseWithNoTrimAvailableBlamesTheAllocatorNotTheCache(): void
    {
        $reading = $this->reading(beforeBytes: 100_000_000, afterBytes: 99_000_000, allocatorTrimmed: null);

        self::assertStringContainsString('malloc_trim', $reading->note());
    }

    /**
     * A Linux PHP without FFI is told where FFI comes from. It is never told to set
     * `ffi.enable`, which changes nothing without the extension.
     */
    public function testNoFfiNamesTheExtensionAndNotTheIniSwitch(): void
    {
        $note = $this->reading(100_000_000, 99_000_000, allocatorTrimmed: null, trimGap: AllocatorTrimGap::NoFfi)->note();

        self::assertStringContainsString('no FFI extension', $note);
        self::assertStringContainsString('ext-ffi', $note);
        self::assertStringNotContainsString('ffi.enable', $note);
    }

    /**
     * A platform with no trim call is not sent after FFI, which would not help there. Its
     * allocator returns pages on its own terms, so the sentence claims neither outcome.
     */
    public function testAPlatformWithoutATrimCallIsNotSentAfterFfi(): void
    {
        foreach ([AllocatorTrimGap::NoTrimCall, AllocatorTrimGap::NoMallocTrim] as $gap) {
            $sentence = $gap->sentence();

            self::assertStringNotContainsStringIgnoringCase('ffi', $sentence, $gap->name);
            self::assertStringContainsString('decides on its own', $sentence, $gap->name);
            self::assertStringNotContainsString('keeps', $sentence, $gap->name);
        }
    }

    /** FFI that is loaded and switched off is named as that, never as a missing extension. */
    public function testFfiSwitchedOffNamesTheSwitchAndNotTheExtension(): void
    {
        $note = $this->reading(100_000_000, 99_000_000, allocatorTrimmed: null, trimGap: AllocatorTrimGap::FfiDisabled)->note();

        self::assertStringContainsString('ffi.enable is not 1', $note);
        self::assertStringNotContainsString('no FFI extension', $note);
    }

    /**
     * Windows and macOS have no `/proc`, so their releases are never measured. The note still
     * says why no trim ran, and says nothing about the pages it could not observe.
     */
    public function testAnUnmeasuredReleaseStillNamesTheTrimGap(): void
    {
        $note = $this->reading(null, null, allocatorTrimmed: null, trimGap: AllocatorTrimGap::NoTrimCall)->note();

        self::assertStringContainsString('could not be read', $note);
        self::assertStringContainsString(AllocatorTrimGap::NoTrimCall->sentence(), $note);
        self::assertStringNotContainsString('barely shrank', $note);
        self::assertStringNotContainsString('malloc_trim', $this->reading(null, null)->note());
    }

    /**
     * The panel shows an unmeasured note alone, so a refused shrink is never reported as a
     * release on Windows or macOS.
     */
    public function testAnUnmeasuredRefusalIsNotReportedAsReleased(): void
    {
        $note = $this->reading(null, null, sqliteReleased: false, allocatorTrimmed: null, trimGap: AllocatorTrimGap::NoTrimCall)->note();

        self::assertStringStartsWith('SQLite refused PRAGMA shrink_memory', $note);
        self::assertStringNotContainsString('Released', $note);
        self::assertStringContainsString('could not be read', $note);
        self::assertStringStartsWith('Released.', $this->reading(null, null)->note());
    }

    private function reading(
        ?int $beforeBytes,
        ?int $afterBytes,
        bool $sqliteReleased = true,
        ?bool $allocatorTrimmed = true,
        ?AllocatorTrimGap $trimGap = null,
    ): MemoryReclaimResult {
        return new MemoryReclaimResult(
            beforeBytes: $beforeBytes,
            afterBytes: $afterBytes,
            metric: MemoryMetric::Pss,
            sqliteReleased: $sqliteReleased,
            phpCyclesCollected: 0,
            allocatorTrimmed: $allocatorTrimmed,
            trimGap: $trimGap,
        );
    }
}
