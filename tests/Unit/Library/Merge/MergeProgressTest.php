<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Core\Models\Result;
use App\Library\Merge\MergeProgress;
use App\Library\Merge\MetadataMergeService;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordingWorkProgress;

/**
 * The merge's progress line.
 *
 * Every assertion here is a regression that actually shipped. Six of the seven
 * `mergeTitles()` call sites announced the merge and passed no chunk callback, so the
 * line froze for the entire pass, at ~111 s per 400-title chunk on the reference library,
 * one of them froze it for four hours and was reported as a hung scan. A seventh
 * cleared nothing, and its label rode ~18,000 later files.
 */
final class MergeProgressTest extends TestCase
{
    /**
     * A merge that runs must SAY WHERE IT IS. Announcing itself once is what the broken
     * call sites already did, so a test that only asserts the label would have passed
     * against every one of them.
     */
    public function testAMergeCountsItsChunksAndNotJustAnnouncesItself(): void
    {
        $progress = new RecordingWorkProgress();

        MergeProgress::mergeTitles($this->mergeOverChunks(3), [1, 2, 3], $progress)
            ->log(...$this->discard());

        self::assertSame([
            'merging metadata',
            'merging metadata: 1/3',
            'merging metadata: 2/3',
            'merging metadata: 3/3',
            '',
        ], $progress->lines);
    }

    /** A deferred merge records its titles for the caller and neither merges nor speaks. */
    public function testADeferredMergeOwesItsTitlesAndDoesNotMerge(): void
    {
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::never())->method('mergeTitles');
        $progress = new RecordingWorkProgress();
        $deferred = new \App\Library\Merge\DeferredMerge();

        $result = MergeProgress::mergeTitlesOrDefer($merge, [4, 5, 4], $progress, $deferred);

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
        self::assertSame([4, 5], $deferred->titleIds());
        self::assertSame([], $progress->lines);
    }

    public function testWithNoDeferredMergeTheTitlesMergeAtOnce(): void
    {
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::once())->method('mergeTitles')->with([4])->willReturn(Result::successWithInt(1));

        MergeProgress::mergeTitlesOrDefer($merge, [4], new RecordingWorkProgress(), null)->log(...$this->discard());
    }

    /**
     *  The clear is asserted as the LAST line, and asserted separately, because it is
     * the half that is invisible when it is missing: nothing looks wrong at the moment
     * of the merge. The damage is that the next few thousand files count under a label
     * describing work that finished minutes ago.
     */
    public function testAMergeClearsItsLabelSoItDoesNotOutliveTheWork(): void
    {
        $progress = new RecordingWorkProgress();

        MergeProgress::mergeTitles($this->mergeOverChunks(1), [7], $progress)
            ->log(...$this->discard());

        self::assertNotSame([], $progress->lines);
        self::assertSame('', $progress->lines[count($progress->lines) - 1], 'the last thing a merge says must be nothing at all');
    }

    /**
     * The scan's merge phase counts titles, never chunks, so its row reads like every other
     * row: `1,000 / 1,500` rather than `1 / 2`.
     */
    public function testTheMergePhaseCountsTitlesForScopedAndWholeLibraryMerges(): void
    {
        $merge = self::createStub(MetadataMergeService::class);
        $chunked = static function (array $ids, ?callable $onChunk): Result {
            if ($onChunk !== null) {
                $onChunk(1, 2, 1000, 1500);
                $onChunk(2, 2, 1500, 1500);
            }

            return Result::successWithInt(0);
        };
        $merge->method('mergeTitles')->willReturnCallback($chunked);
        $merge->method('mergeAll')->willReturnCallback(static fn(?callable $onChunk = null): Result => $chunked([], $onChunk));
        $scoped = new RecordingWorkProgress();
        $whole = new RecordingWorkProgress();

        MergeProgress::mergeAsPhase($merge, [1, 2, 3], $scoped)->log(...$this->discard());
        MergeProgress::mergeAsPhase($merge, null, $whole)->log(...$this->discard());

        self::assertSame(
            [[[0, 3], [1000, 1500], [1500, 1500]], [[1000, 1500], [1500, 1500]], [], []],
            [$scoped->counts, $whole->counts, $scoped->lines, $whole->lines],
        );
    }

    /** The whole-library twin is wired identically. It is the one measured in hours. */
    public function testMergeAllAlsoCountsAndClears(): void
    {
        $progress = new RecordingWorkProgress();

        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeAll')->willReturnCallback(
            static function (?callable $onChunk = null): Result {
                if ($onChunk !== null) {
                    $onChunk(1, 2);
                    $onChunk(2, 2);
                }
                return Result::successWithInt(0);
            },
        );

        MergeProgress::mergeAll($merge, $progress)->log(...$this->discard());

        self::assertSame([
            'merging metadata',
            'merging metadata: 1/2',
            'merging metadata: 2/2',
            '',
        ], $progress->lines);
    }

    /**
     * A caller may name the pass something truer than the default. The mediainfo phase
     * calls its per-chunk album merge "reconciling music tags", and the counter and the
     * clear must follow the label it was given, not the default one.
     */
    public function testACustomLabelCarriesThroughTheCounterAndTheClear(): void
    {
        $progress = new RecordingWorkProgress();

        MergeProgress::mergeTitles($this->mergeOverChunks(2), [1], $progress, 'reconciling music tags')
            ->log(...$this->discard());

        self::assertSame([
            'reconciling music tags',
            'reconciling music tags: 1/2',
            'reconciling music tags: 2/2',
            '',
        ], $progress->lines);
    }

    /**
     * Nothing to merge means nothing to say. Announcing a merge that will not happen
     * would leave a label behind for the next step to inherit. The same sticky-note
     * failure, reached from the opposite direction.
     */
    public function testAnEmptyMergeSaysNothingAtAll(): void
    {
        $progress = new RecordingWorkProgress();

        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturn(Result::successWithInt(0));

        MergeProgress::mergeTitles($merge, [], $progress)->log(...$this->discard());

        self::assertSame([], $progress->lines);
    }

    /** Large counts are grouped, because the line is read at a glance on a narrow chip. */
    public function testChunkCountsAreThousandsSeparated(): void
    {
        $progress = new RecordingWorkProgress();

        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturnCallback(
            static function (array $ids, ?callable $onChunk = null): Result {
                if ($onChunk !== null) {
                    $onChunk(1234, 5678);
                }
                return Result::successWithInt(0);
            },
        );

        MergeProgress::mergeTitles($merge, [1], $progress)->log(...$this->discard());

        self::assertContains('merging metadata: 1,234/5,678', $progress->lines);
    }

    /**
     * A merge service whose `mergeTitles()` drives `$onChunk` the agreed number of times
     * and reports success.
     */
    private function mergeOverChunks(int $chunks): MetadataMergeService
    {
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturnCallback(
            static function (array $ids, ?callable $onChunk = null) use ($chunks): Result {
                if ($onChunk !== null) {
                    for ($i = 1; $i <= $chunks; $i++) {
                        $onChunk($i, $chunks);
                    }
                }
                return Result::successWithInt(0);
            },
        );

        return $merge;
    }

    /**
     * Every Result must be logged before it dies (docs/RESULT_FLOW.md), and these tests
     * are about the progress line rather than the Result, so they discard it explicitly.
     *
     * @return array{0: \App\Core\Utils\ResultHandler, 1: string}
     */
    private function discard(): array
    {
        return [new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)), __CLASS__];
    }
    /** A failed merge preserves its failure and clears the completed progress label. */
    public function testMergeFailuresAreReturnedAndTheProgressLabelIsCleared(): void
    {
        $failure = Result::databaseFailure('Merge refused');
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::once())->method('mergeTitles')->with([3], self::isCallable())->willReturn($failure);
        $merge->expects(self::once())->method('mergeAll')->with(self::isCallable())->willReturn($failure);

        foreach ([
            fn(RecordingWorkProgress $progress): Result => MergeProgress::mergeTitles($merge, [3], $progress, 'Title merge'),
            fn(RecordingWorkProgress $progress): Result => MergeProgress::mergeAll($merge, $progress, 'Title merge'),
        ] as $run) {
            $progress = new RecordingWorkProgress();
            self::assertSame($failure, $run($progress)->log(...$this->discard()));
            self::assertSame(['Title merge', ''], $progress->lines);
        }
    }

}
