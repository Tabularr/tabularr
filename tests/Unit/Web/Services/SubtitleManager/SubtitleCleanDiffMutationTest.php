<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\Web\Presenters\Diff\CueDiffChoice;
use App\Web\Presenters\Diff\CueDiffCue;
use App\Web\Presenters\Diff\CueDiffRow;
use App\Web\Services\SubtitleManager\SubtitleCleanDiff;
use PHPUnit\Framework\TestCase;

/** Pins the row contract and the order in which nearby cues are consumed. */
final class SubtitleCleanDiffMutationTest extends TestCase
{
    public function testTheRowKeepsItsIdentityChoiceAndIndependentCueStyles(): void
    {
        $cue = new Cue(7, 61_250, 62_000, "Sound\nSong", '<i>Sound</i>', true, true, true);
        $identity = '61250:' . hash('sha256', '<i>Sound</i>');
        $view = SubtitleCleanDiff::rows(new CueList([$cue]), new CueList([]), [], false, [$identity => 'remove'], 3);

        $cueShape = new CueDiffCue(7, '00:01:01,250', 61_250, 62_000, ['Sound', 'Song'], 'is-italic is-sound is-lyrics', false, false);
        $row = $view->rows[0];

        self::assertSame([0, 'same', 1, 'Removed', ''], [$row->pos, $row->kind, $row->run, $row->label, $row->reason]);
        self::assertEquals([$cueShape], $row->before);
        self::assertEquals([$cueShape], $row->after);
        self::assertEquals(new CueDiffChoice($identity, CueDiffChoice::UNDO, true), $row->choice);
    }

    public function testAChangeStartsANewRunEvenWhenItIsTheFirstCue(): void
    {
        $first = $this->cue(1, 1000);
        $before = new CueList([$first, $this->cue(2, 2000)]);
        $changes = [['identity' => SubtitleCleanDiff::identity($first), 'originalIndex' => 1, 'kind' => 'corrected', 'score' => 0, 'reason' => 'Corrected.', 'corrected' => '']];

        $view = SubtitleCleanDiff::rows($before, $before, $changes, false, [], 3);

        self::assertSame([0, 1], array_map(static fn(CueDiffRow $row): int => $row->run, $view->rows));
    }

    public function testAnAfterCueUsesTheEarlierNeighborBeforeTheLaterOne(): void
    {
        $before = new CueList([$this->cue(1, 999), $this->cue(2, 1001)]);
        $after = new CueList([$this->cue(8, 1000)]);

        $view = SubtitleCleanDiff::rows($before, $after, [], true, [], 3);

        self::assertSame([8, null], array_map(static fn(CueDiffRow $row): ?int => $row->after[0]->n ?? null, $view->rows));
    }

    public function testEachAfterCueConsumesOnlyOneMatchingSourceCue(): void
    {
        $before = new CueList([$this->cue(1, 1000), $this->cue(2, 999), $this->cue(3, 1001)]);
        $view = SubtitleCleanDiff::rows($before, new CueList([$this->cue(8, 1000)]), [], true, [], 3);

        self::assertSame([8, null, null], array_map(static fn(CueDiffRow $row): ?int => $row->after[0]->n ?? null, $view->rows));
    }

    private function cue(int $index, int $start): Cue
    {
        return new Cue($index, $start, $start + 500, 'Plain', 'Plain', false, false, false);
    }
}
