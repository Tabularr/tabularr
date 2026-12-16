<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\Web\Services\NewSubtitleWalk;
use App\Web\Services\SubtitleManager\SubtitleTree;
use App\Web\Services\SubtitleManager\SubtitleTreeTrack;
use App\Web\Services\SubtitleManager\SubtitleTreeVideo;
use PHPUnit\Framework\TestCase;

/**
 * The walk of Edit Subtitles through the subtitles of its tree that wait on New Subtitles, which
 * Checked in the dialog's strip follows.
 */
final class NewSubtitleWalkTest extends TestCase
{
    /**
     * Review on the second subtitle of a video with three starts there, goes on in the tree's
     * order, and comes back round to the first, so every subtitle of the video is a step.
     */
    public function testAReviewOfOneSubtitleWalksThroughTheOtherWaitingSubtitlesOfItsVideo(): void
    {
        $tree = self::tree(self::video(10, [self::external('a', 101), self::external('b', 102), self::external('c', 103)]));
        $walk = NewSubtitleWalk::of($tree, [self::listing(1, 101), self::listing(2, 102), self::listing(3, 103)], [2]);

        self::assertSame([2, 3, 1], $walk->ids);
        self::assertSame(2, $walk->start());
        self::assertSame('b', $walk->startSource());
        self::assertSame([1 => 'a', 2 => 'b', 3 => 'c'], $walk->sources);
    }

    /**
     * A subtitle of the tree that is already checked is no step, and the dialog labels its row,
     * so Checked skips it.
     */
    public function testACheckedSubtitleIsNoStepAndIsListedAmongTheChecked(): void
    {
        $tree = self::tree(self::video(10, [self::external('a', 101), self::external('b', 102), self::external('c', 103)]));
        $walk = NewSubtitleWalk::of($tree, [self::listing(1, 101), self::listing(2, 102, checkedAt: '2026-12-01 10:00:00'), self::listing(3, 103)], [1]);

        self::assertSame([1, 3], $walk->ids);
        self::assertSame([2], $walk->checked);
        self::assertSame(['steps' => [1, 3], 'sources' => [1 => 'a', 2 => 'b', 3 => 'c'], 'checked' => ['b']], $walk->forDialog());
    }

    /**
     * A Review of a selection starts at the first selected row the tree holds in its own order,
     * whatever order the page sent them in, and an ignored subtitle is no step.
     */
    public function testAReviewOfASelectionStartsAtTheFirstSelectedRowInTheTreesOrder(): void
    {
        $tree = self::tree(
            self::video(10, [self::external('a', 101)]),
            self::video(20, [self::external('b', 201), self::track('t', 20, 3)]),
            self::video(30, [self::external('c', 301)]),
        );
        $walk = NewSubtitleWalk::of($tree, [
            self::listing(1, 101),
            self::listing(2, 201),
            self::listing(4, 20, trackNumber: 3),
            self::listing(3, 301),
            self::listing(5, 301, ignoredAt: '2026-12-01 10:00:00'),
        ], [3, 2]);

        self::assertSame([2, 4, 3, 1], $walk->ids);
        self::assertSame('t', $walk->sources[4]);
    }

    /**
     * A Review of a selection selects every subtitle it named that the tree holds, the walk's start
     * first, and none of the videos' other subtitles, such as an older subtitle file, an embedded
     * track, or a new subtitle the selection left out, so a step acts on exactly the named ones.
     */
    public function testAReviewOfASelectionSelectsEverySubtitleItNamedAndNoOther(): void
    {
        $tree = self::tree(
            self::video(10, [self::external('older', 100), self::track('embedded', 10, 2), self::external('b', 102), self::external('c', 103)]),
            self::video(20, [self::external('d', 201)]),
        );
        $walk = NewSubtitleWalk::of($tree, [self::listing(1, 100, checkedAt: '2026-11-01 10:00:00'), self::listing(2, 102), self::listing(3, 103), self::listing(4, 201)], [4, 9, 2]);

        self::assertSame(2, $walk->start());
        self::assertSame(['b', 'd'], $walk->selectedSources([4, 9, 2]));
    }

    /**
     * A Review of one row selects that row's subtitle alone, though its video holds an embedded
     * track, an older subtitle file, and another new subtitle that the walk goes on to.
     */
    public function testAReviewOfOneRowSelectsItsSubtitleAlone(): void
    {
        $tree = self::tree(self::video(10, [self::track('embedded', 10, 2), self::external('older', 100), self::external('b', 102), self::external('c', 103)]));
        $walk = NewSubtitleWalk::of($tree, [self::listing(1, 100, checkedAt: '2026-11-01 10:00:00'), self::listing(2, 102), self::listing(3, 103)], [2]);

        self::assertSame([2, 3], $walk->ids);
        self::assertSame(['b'], $walk->selectedSources([2]));
    }

    /**
     * A row the tree does not hold, such as one whose file is gone, still opens the strip, and
     * the walk goes on to the tree's subtitles after it.
     */
    public function testARowTheTreeDoesNotHoldStillStartsTheWalk(): void
    {
        $tree = self::tree(self::video(10, [self::external('a', 101)]));
        $walk = NewSubtitleWalk::of($tree, [self::listing(1, 101)], [9]);

        self::assertSame([9, 1], $walk->ids);
        self::assertSame('', $walk->startSource());
    }

    /**
     * A Review of a selection names the selected rows the tree does not hold, such as one whose
     * file is not on disk, so the strip can say how many it could not show, and that holds when
     * the first selected row is one of them, where the walk starts at the first row it holds.
     */
    public function testAReviewOfASelectionNamesTheSelectedRowsTheTreeDoesNotHold(): void
    {
        $tree = self::tree(self::video(10, [self::external('a', 101), self::external('c', 103)]));
        $walk = NewSubtitleWalk::of($tree, [self::listing(1, 101), self::listing(3, 103)], [9, 1, 8, 3]);

        self::assertSame([1, 3], $walk->ids);
        self::assertSame([9, 8], $walk->missing);
    }

    /** A Review of one row opens on that row, held or not, so it names no row as missing. */
    public function testAReviewOfOneRowNamesNoRowAsMissing(): void
    {
        $walk = NewSubtitleWalk::of(self::tree(self::video(10, [self::external('a', 101)])), [self::listing(1, 101)], [9]);

        self::assertSame([], $walk->missing);
    }

    /** A dialog that Review did not open has no walk. */
    public function testNoRowAskedForGivesNoWalk(): void
    {
        $walk = NewSubtitleWalk::of(self::tree(self::video(10, [self::external('a', 101)])), [self::listing(1, 101)], []);

        self::assertSame([], $walk->ids);
        self::assertSame(0, $walk->start());
    }

    private static function tree(SubtitleTreeVideo ...$videos): SubtitleTree
    {
        return new SubtitleTree(array_values($videos), [], [], false, 500, []);
    }

    /** @param list<SubtitleTreeTrack> $tracks */
    private static function video(int $id, array $tracks): SubtitleTreeVideo
    {
        return new SubtitleTreeVideo($id, '', 'Video ' . $id, 'video-' . $id . '.mkv', $tracks, false, true);
    }

    private static function external(string $id, int $fileId): SubtitleTreeTrack
    {
        return self::trackRow('external:0:/subs/' . $id . '.srt', $id, true, null, $fileId);
    }

    private static function track(string $id, int $videoId, int $number): SubtitleTreeTrack
    {
        return self::trackRow('embedded:' . $videoId . ':order:' . $number, $id, false, $number, null);
    }

    private static function trackRow(string $key, string $id, bool $external, ?int $number, ?int $fileId): SubtitleTreeTrack
    {
        return new SubtitleTreeTrack($key, $id, $external, $id, $number, $id . '.srt', ['en'], 'English', false, false, false, false, 'SRT', null, false, false, [], [], subtitleFileId: $fileId);
    }

    private static function listing(int $id, int $fileId, ?int $trackNumber = null, ?string $checkedAt = null, ?string $ignoredAt = null): NewSubtitleListing
    {
        return new NewSubtitleListing(
            id: $id,
            mediaFileId: $fileId,
            trackNumber: $trackNumber,
            fileName: 'file-' . $id,
            filePath: '/subs/file-' . $id,
            source: NewSubtitleSource::Scan,
            reason: NewSubtitleReason::New,
            listedAt: '2026-12-01 09:00:00',
            checkedAt: $checkedAt,
            titleId: 1,
            title: 'Show',
            year: null,
            titleKind: 'series',
            season: 1,
            episode: 1,
            ignoredAt: $ignoredAt,
        );
    }
}
