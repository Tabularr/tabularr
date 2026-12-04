<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\Web\Presenters\Diff\CueDiffRow;
use App\Web\Services\SubtitleManager\SubtitleConvertDiff;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Holds cue pairing boundaries and the conversion notes shown beside each cue. */
final class SubtitleConvertDiffMutationTest extends TestCase
{
    #[DataProvider('pairingBoundaries')]
    public function testThePairingToleranceIncludesBothEdges(int $shift, bool $paired): void
    {
        $before = new CueList([self::cue(1, 1000, 'Original')]);
        $after = new CueList([self::cue(8, 1000 + $shift, 'Converted')]);
        $view = SubtitleConvertDiff::rows(self::converted($before, $after), null);

        self::assertSame($paired ? 8 : null, ($view->rows[0]->after[0] ?? null)?->n);
        self::assertSame($paired ? 'same' : 'dropped', $view->rows[0]->kind);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function pairingBoundaries(): iterable
    {
        yield 'earlier edge' => [-10, true];
        yield 'later edge' => [10, true];
        yield 'before tolerance' => [-11, false];
        yield 'after tolerance' => [11, false];
        yield 'same start' => [0, true];
    }

    public function testRepeatedStartsConsumeDifferentAfterCuesInOrder(): void
    {
        $before = new CueList([self::cue(1, 1000, 'First'), self::cue(2, 1000, 'Second'), self::cue(3, 1000, 'Third')]);
        $after = new CueList([self::cue(8, 1000, 'One'), self::cue(9, 1000, 'Two')]);
        $view = SubtitleConvertDiff::rows(self::converted($before, $after), null);

        self::assertSame([8, 9, null], array_map(static fn(CueDiffRow $row): ?int => $row->after[0]->n ?? null, $view->rows));
        self::assertSame([1, 1, 0], array_map(static fn(CueDiffRow $row): int => $row->run, $view->rows));
        self::assertSame(3, $view->beforeCount);
        self::assertSame(2, $view->afterCount);
    }

    public function testTheNearestStartWinsBeforeAnEarlierCandidate(): void
    {
        $before = new CueList([self::cue(1, 1000, 'Source')]);
        $after = new CueList([self::cue(8, 990, 'Far'), self::cue(9, 1001, 'Near')]);
        $view = SubtitleConvertDiff::rows(self::converted($before, $after), null);

        self::assertSame(9, ($view->rows[0]->after[0] ?? null)?->n);
    }

    public function testAChangedCueSeparatesTwoUnchangedRuns(): void
    {
        $cues = new CueList([self::cue(1, 1000, 'One'), self::cue(2, 2000, '<b>Two</b>'), self::cue(3, 3000, 'Three'), self::cue(4, 4000, 'Four')]);
        $converted = self::converted($cues, $cues);
        $converted['changes'] = [['index' => 2, 'kind' => 'tags_converted', 'reason' => '']];
        $view = SubtitleConvertDiff::rows($converted, null);

        self::assertSame([1, 0, 2, 2], array_map(static fn(CueDiffRow $row): int => $row->run, $view->rows));
        self::assertSame('Bold converted.', $view->rows[1]->reason);
        self::assertSame(3, $view->sameCount);
    }

    #[DataProvider('markupNotes')]
    public function testEachMarkupNoteNamesItsOwnEffect(string $markup, string $kind, string $reason): void
    {
        $before = new CueList([self::cue(1, 1000, $markup)]);
        $after = new CueList([self::cue(8, 1000, 'Plain')]);
        $converted = self::converted($before, $after);
        $converted['changes'] = [['index' => 1, 'kind' => $kind, 'reason' => '']];

        self::assertSame($reason, SubtitleConvertDiff::rows($converted, null)->rows[0]->reason);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function markupNotes(): iterable
    {
        yield 'underline' => ['<U>Words</U>', 'tags_converted', 'Underline converted.'];
        yield 'ASS bold' => ['{\\b1}Words', 'tags_converted', 'Bold converted.'];
        yield 'ASS underline' => ['{\\u1}Words', 'tags_converted', 'Underline converted.'];
        yield 'tag fallback' => ['Words', 'tags_converted', 'Tags converted.'];
        yield 'free position' => ['{\\move(0,0,1,1)}Words', 'effects_dropped', 'Free position dropped.'];
        yield 'drawing' => ['{\\p2}Words', 'effects_dropped', 'Drawing dropped.'];
        yield 'style fallback' => ['Words', 'effects_dropped', 'Styling dropped.'];
        yield 'numbered color' => ['{\\2c&HFFFFFF&}Words', 'effects_dropped', 'Color dropped.'];
    }

    public function testCorrectionReasonsRemainOnTheirOwnCue(): void
    {
        $cues = new CueList([self::cue(1, 1000, 'One'), self::cue(2, 2000, 'Two')]);
        $converted = self::converted($cues, $cues);
        $converted['changes'] = [['index' => 2, 'kind' => 'corrected', 'reason' => 'Repairs the character.']];
        $view = SubtitleConvertDiff::rows($converted, null);

        self::assertSame(['same', 'corrected'], array_map(static fn(CueDiffRow $row): string => $row->kind, $view->rows));
        self::assertSame(['', 'Repairs the character.'], array_map(static fn(CueDiffRow $row): string => $row->reason, $view->rows));
        self::assertSame(1, $view->count('corrected'));
    }

    public function testMarkupLinesNormalizeBothBreakSpellingsAndWindowsNewlines(): void
    {
        $cues = new CueList([self::cue(1, 1000, "a\\Nb\\nc\r\nd"), self::cue(2, 2000, '')]);
        $view = SubtitleConvertDiff::rows(self::converted($cues, $cues), null);

        self::assertSame(['a', 'b', 'c', 'd'], $view->rows[0]->before[0]->lines);
        self::assertSame([], $view->rows[1]->before[0]->lines);
        self::assertTrue($view->rows[0]->before[0]->markup);
    }

    private static function cue(int $index, int $start, string $text): Cue
    {
        return new Cue($index, $start, $start + 500, $text, $text, false, false, false);
    }

    /** @return array{before: CueList, after: CueList, afterText: string, changes: list<array{index: int, kind: string, reason: string}>, keeps: list<string>, drops: list<string>} */
    private static function converted(CueList $before, CueList $after): array
    {
        return ['before' => $before, 'after' => $after, 'afterText' => '', 'changes' => [], 'keeps' => [], 'drops' => []];
    }
}
