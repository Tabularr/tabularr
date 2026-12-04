<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Conversion;

use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Conversion\AssSrtConversion;
use App\MediaProcessing\Subtitles\Conversion\AssSrtConverter;
use App\MediaProcessing\Subtitles\Conversion\AssSrtTextConverter;
use App\MediaProcessing\Subtitles\Conversion\AssTagsKept;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Subtitles\CueListLoaderFactory;

/** Pins the translation table and the visible spans after placement is removed. */
final class AssSrtConverterTest extends TestCase
{
    #[DataProvider('formatting')]
    public function testTranslationTable(string $before, string $after, string $kind, bool $translated): void
    {
        $result = $this->convert([[0, 5000, $before]]);
        self::assertSame($after, $result->cues->cues[0]->markup ?? '');
        self::assertArrayHasKey($kind, $translated ? $result->translated : $result->removed);
    }

    /** @return iterable<string, array{string, string, string, bool}> */
    public static function formatting(): iterable
    {
        yield 'italic' => ['{\\i1}Alpha{\\i0} beta', '<i>Alpha</i> beta', 'i', true];
        yield 'bold switch' => ['{\\b1}Alpha{\\b0} beta', '<b>Alpha</b> beta', 'b', true];
        yield 'bold weight' => ['{\\b700}Alpha{\\b600} beta', '<b>Alpha</b> beta', 'b', true];
        yield 'underline' => ['{\\u1}Alpha{\\u0} beta', '<u>Alpha</u> beta', 'u', true];
        yield 'reset' => ['{\\i1\\b1\\u1}Alpha{\\r} beta', '<i><b><u>Alpha</u></b></i> beta', 'r', true];
        yield 'line break inside italics' => ['<i>Alpha\\Nbeta</i>', "<i>Alpha\nbeta</i>", 'N', true];
        yield 'soft break' => ['Alpha\\nbeta', 'Alpha beta', 'n', true];
        yield 'hard space' => ['Alpha\\hbeta', 'Alpha beta', 'h', true];
        yield 'position' => ['{\\pos(20,30)}Alpha', 'Alpha', 'pos', false];
        yield 'drawing' => ['{\\p1}m 0 0 l 20 20{\\p0}Alpha', 'Alpha', 'p', false];
        yield 'drawing only' => ['{\\p1}m 0 0 l 20 20', '', 'p', false];
        yield 'color' => ['{\\c&HFFFFFF&}Alpha', 'Alpha', 'c', false];
        yield 'effect containing italic' => ['{\\t(0,500,\\i1\\fs40)}Alpha', 'Alpha', 't', false];
        foreach (['1c&HFF&', '2c&HFF&', '3c&HFF&', '4c&HFF&', 'alpha&H00&', 'fnSerif', 'fs30', 'fscx120', 'frz30', 'fax1', 'bord2', 'shad1', 'be1', 'blur2', 'fad(1,2)', 'fade(1,2,3,4,5,6,7)', 'k30', 'kf30', 'ko30', 'clip(1,2,3,4)', 'iclip(1,2,3,4)', 'q2', 's1', 'unknown9', 'move(1,2,3,4)', 'org(2,3)', 'an8', 'a6'] as $tag) {
            preg_match('/^(?:[1-4]c|[a-zA-Z]+)/', $tag, $kind);
            yield $tag => ['{\\' . $tag . '}Alpha', 'Alpha', str_starts_with($tag, 'fn') ? 'fn' : ($kind[0] ?? $tag), false];
        }
    }

    public function testTagsCloseAtCueEndWithoutEmptyOrSelfNestedPairs(): void
    {
        $result = $this->convert([[0, 5000, '{\\i1}{\\i0}{\\i1}<i>Alpha{\\i1}</i> beta']]);
        self::assertSame('<i>Alpha beta</i>', $result->cues->cues[0]->markup);
    }

    public function testLiteralBracesAndExistingSrtMarkupStay(): void
    {
        $result = $this->convert([[0, 5000, '{caption} <i>Alpha</i> {braces}']]);
        self::assertFalse($result->changed());
        self::assertSame('{caption} <i>Alpha</i> {braces}', $result->cues->cues[0]->markup);
    }

    public function testLongOverlapIsSlicedWithTopTextFirstForTheWholeSpan(): void
    {
        $result = $this->convert([[1000, 6000, '{\\an8}Sign'], [3000, 8000, 'Dialogue']]);
        self::assertSame([[1000, 3000, 'Sign'], [3000, 6000, "Sign\nDialogue"], [6000, 8000, 'Dialogue']], $this->rows($result));
        self::assertSame(2, $result->merged);
        self::assertSame(1, $result->mergedGroups);
        self::assertSame([1, 2, 3], array_column($result->cues->cues, 'index'));
    }

    public function testShortOverlapTrimsOnlyTheEarlierTailAndKeepsTheGap(): void
    {
        $result = $this->convert([[1000, 4000, '{\\an8}Sign'], [3800, 8000, 'Dialogue']]);
        self::assertSame([[1000, 3775, 'Sign'], [3800, 8000, 'Dialogue']], $this->rows($result));
        self::assertSame(1, $result->trimmed);
        self::assertSame(0, $result->merged);
    }

    public function testThreeRanksAndDuplicateSignLayers(): void
    {
        $result = $this->convert([[1000, 6000, 'Bottom'], [1000, 6000, '{\\pos(2,3)}Middle'], [1000, 6000, '{\\a6}Top'], [1000, 6000, '{\\an8}Top']]);
        self::assertSame([[1000, 6000, "Top\nMiddle\nBottom"]], $this->rows($result));
        self::assertSame(4, $result->merged);
        self::assertSame(3, $result->largestMergedLines);
    }

    public function testUnpositionedOverlapsStayAndIsolatedPositionOnlyLosesItsTag(): void
    {
        $result = $this->convert([[1000, 6000, '{\\i1}Alpha'], [3000, 8000, 'Beta'], [10000, 12000, '{\\move(1,2,3,4)}Sign']]);
        self::assertSame([[1000, 6000, '<i>Alpha</i>'], [3000, 8000, 'Beta'], [10000, 12000, 'Sign']], $this->rows($result));
        self::assertSame(0, $result->merged);
    }

    public function testAKeptPositionTagStaysInFrontOfTheTextAndTheRestIsTranslated(): void
    {
        $result = $this->convert([[0, 5000, '{\\an8\\fs30}{\\i1}Alpha{\\i0} beta']], new AssTagsKept(positions: true));
        self::assertSame('{\\an8}<i>Alpha</i> beta', $result->cues->cues[0]->markup);
        self::assertArrayNotHasKey('an', $result->removed);
        self::assertArrayHasKey('fs', $result->removed);
    }

    public function testATopCueWithAKeptPositionStaysItsOwnCueOverTheDialogue(): void
    {
        $result = $this->convert([[1000, 6000, '{\\an8}Sign'], [2000, 5000, 'Words']], new AssTagsKept(positions: true));
        self::assertSame([[1000, 6000, '{\\an8}Sign'], [2000, 5000, 'Words']], $this->rows($result));
        self::assertSame(0, $result->merged);
    }

    public function testListedTagsAreKeptAndTheDrawingTagNever(): void
    {
        $kept = new AssTagsKept(tags: ['pos', '{\\fs20}', 'p']);
        $result = $this->convert([[0, 5000, '{\\pos(20,30)\\fs20\\fs30}Alpha'], [6000, 9000, '{\\p1}m 0 0 l 20 20{\\p0}Beta']], $kept);
        self::assertSame(['{\\pos(20,30)\\fs20}Alpha', 'Beta'], array_column($this->rows($result), 2));
        self::assertArrayHasKey('p', $result->removed);
    }

    public function testDrawingOnlyCueIsDeletedAndNeverConsumesItsNeighbors(): void
    {
        $result = $this->convert([[0, 5000, '{\\p1}m 0 0 l 20 20'], [2000, 6000, 'Words']]);
        self::assertSame([[2000, 6000, 'Words']], $this->rows($result));
        self::assertSame(1, $result->deleted);
    }

    public function testDrawingWithOnlyStyledWhitespaceIsDeleted(): void
    {
        $result = $this->convert([[0, 5000, '{\\i1} {\\p1}m 0 0 l 20 20']]);
        self::assertTrue($result->cues->isEmpty());
        self::assertSame(1, $result->deleted);
    }

    public function testACueLeftWithNoTextIsDeleted(): void
    {
        $result = $this->convert([[0, 1000, '{\\an8}'], [2000, 3000, '{\\fad(100,100)} '], [4000, 5000, 'Words']]);
        self::assertSame([[4000, 5000, 'Words']], $this->rows($result));
        self::assertSame(2, $result->deleted);
    }

    public function testAShortCueInsideALongerOneIsSlicedSoTheLongerKeepsItsEnd(): void
    {
        $result = $this->convert([[0, 5000, 'Dialogue'], [4700, 4900, '{\\an8}Sign']]);
        self::assertSame([[0, 4700, 'Dialogue'], [4700, 4900, "Sign\nDialogue"], [4900, 5000, 'Dialogue']], $this->rows($result));
        self::assertSame(0, $result->trimmed);
    }

    public function testIdenticalVisibleTextWithDifferentFormattingAppearsOnce(): void
    {
        $result = $this->convert([[1000, 6000, '{\\an8}<i>Sign</i>'], [1000, 6000, 'Sign']]);
        self::assertSame([[1000, 6000, '<i>Sign</i>']], $this->rows($result));
    }

    public function testTextThatLooksLikeMarkupStillTellsLayersApart(): void
    {
        $result = $this->convert([[1000, 6000, '{\\an8}I <3 you'], [1000, 6000, 'I <3 them']]);
        self::assertSame([[1000, 6000, "I <3 you\nI <3 them"]], $this->rows($result));
    }

    public function testA500MillisecondOverlapIsSliced(): void
    {
        $result = $this->convert([[1000, 4000, '{\\an8}Sign'], [3500, 8000, 'Dialogue']]);
        self::assertSame([[1000, 3500, 'Sign'], [3500, 4000, "Sign\nDialogue"], [4000, 8000, 'Dialogue']], $this->rows($result));
        self::assertSame(0, $result->trimmed);
    }

    public function testLegacyMiddleAlignmentAndExplicitBottomOverridePosition(): void
    {
        $result = $this->convert([[1000, 6000, '{\\pos(2,3)\\an2}Bottom'], [1000, 6000, '{\\a10}Middle'], [1000, 6000, '{\\a5}Top']]);
        self::assertSame([[1000, 6000, "Top\nMiddle\nBottom"]], $this->rows($result));
    }

    public function testOriginAloneKeepsBottomRank(): void
    {
        $result = $this->convert([[1000, 6000, '{\\org(2,3)}Bottom'], [1000, 6000, '{\\an5}Middle']]);
        self::assertSame([[1000, 6000, "Middle\nBottom"]], $this->rows($result));
    }

    #[DataProvider('encodings')]
    public function testByteEncodingAndLineEndingsSurvive(string $encoding, string $bom, string $ending): void
    {
        $plain = "1{$ending}00:00:01,000 --> 00:00:03,000{$ending}{\\i1}Café{\\i0}{$ending}{$ending}";
        $bytes = $bom . mb_convert_encoding($plain, $encoding, 'UTF-8');
        $converter = self::textConverter();
        $read = $converter->convert($bytes);
        self::assertTrue($read->isSuccess());
        $after = $read->getValue();
        self::assertSame($bom . mb_convert_encoding(str_replace(['{\\i1}', '{\\i0}'], ['<i>', '</i>'], $plain), $encoding, 'UTF-8'), $after->text);
        $again = $converter->convert($after->text);
        self::assertTrue($again->isSuccess());
        self::assertFalse($again->getValue()->conversion->changed());
        self::assertSame($after->text, $again->getValue()->text);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function encodings(): iterable
    {
        yield 'utf8' => ['UTF-8', '', "\n"];
        yield 'utf8 bom crlf' => ['UTF-8', "\xEF\xBB\xBF", "\r\n"];
        yield 'utf16 little' => ['UTF-16LE', "\xFF\xFE", "\r\n"];
        yield 'utf16 big' => ['UTF-16BE', "\xFE\xFF", "\r"];
        yield 'windows1252' => ['Windows-1252', '', "\r\n"];
    }

    public static function textConverter(): AssSrtTextConverter
    {
        return new AssSrtTextConverter(CueListLoaderFactory::real(), self::converter(), new ResultHandler(FileTransferFactory::silentLogger()));
    }

    private static function converter(): AssSrtConverter
    {
        return new AssSrtConverter(new CueFactory(new CueAnalyzer()));
    }

    /** @param list<array{int, int, string}> $rows */
    private function convert(array $rows, AssTagsKept $kept = new AssTagsKept()): AssSrtConversion
    {
        $factory = new CueFactory(new CueAnalyzer());
        $cues = [];
        foreach ($rows as $i => [$start, $end, $text]) {
            $cues[] = $factory->create($i + 1, $start, $end, $text);
        }
        return self::converter()->convert(new CueList($cues), $kept);
    }

    /** @return list<array{int, int, string}> */
    private function rows(AssSrtConversion $result): array
    {
        return array_map(static fn($cue): array => [$cue->startMs, $cue->endMs, $cue->markup], $result->cues->cues);
    }
}
