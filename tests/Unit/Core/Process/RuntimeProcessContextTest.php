<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\RuntimeProcessContext;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see RuntimeProcessContext}. The shared per-run state singleton.
 *
 * Pinned: the mainProcessName round-trip (default empty), and the process token contract.
 * it defaults to the OS pid, is stable across reads within a process (a temp file's creator
 * and its cleanup must compute the same path), and can be pinned by the test seam.
 */
final class RuntimeProcessContextTest extends TestCase
{
    public function testMainProcessNameDefaultsEmptyAndRoundTrips(): void
    {
        $ctx = new RuntimeProcessContext();
        self::assertSame('', $ctx->getMainProcessName());

        $ctx->setMainProcessName('subtitle-cleaner');
        self::assertSame('subtitle-cleaner', $ctx->getMainProcessName());
    }

    /** The work runs under the other name, and the run has its own name back after it, even when the work throws. */
    public function testActingForGivesTheRunItsOwnNameBackAfterTheWork(): void
    {
        $ctx = new RuntimeProcessContext();
        $ctx->setMainProcessName('AcceptStagedOutput');

        self::assertSame('SplitMultiEpisodeFile', $ctx->actingFor('SplitMultiEpisodeFile', static fn(): string => $ctx->getMainProcessName()));
        self::assertSame('AcceptStagedOutput', $ctx->getMainProcessName());

        // Work that ends in an error still gives the run its own name back.
        $this->expectException(\DivisionByZeroError::class);
        try {
            $ctx->actingFor('ConvertToMkv', static fn(): int => intdiv(1, 0));
        } finally {
            self::assertSame('AcceptStagedOutput', $ctx->getMainProcessName());
        }
    }

    public function testProcessTokenDefaultsToThePid(): void
    {
        $ctx = new RuntimeProcessContext();

        self::assertSame((string) getmypid(), $ctx->getProcessToken());
    }

    public function testProcessTokenIsStableAcrossReads(): void
    {
        $ctx = new RuntimeProcessContext();

        // Two reads must agree. The creator and cleanup of a temp file rely on it.
        self::assertSame($ctx->getProcessToken(), $ctx->getProcessToken());
    }

    public function testProcessTokenCanBePinnedByTheSeam(): void
    {
        $ctx = new RuntimeProcessContext();
        $ctx->setProcessToken('worker-7');

        self::assertSame('worker-7', $ctx->getProcessToken());
    }
}
