<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Joining;

use App\MediaProcessing\Joining\JoinedChapters;
use PHPUnit\Framework\TestCase;

/** Each part's chapters move to the part's start, and a start with no chapter gets `Part N`. */
final class JoinedChaptersTest extends TestCase
{
    public function testAPartWithAChapterAtItsStartGetsNoPartChapter(): void
    {
        $xml = JoinedChapters::xml([
            JoinedChapters::fromXml(self::chapterXml(['00:00:00.000000000' => 'Opening', '00:00:05.000000000' => 'Middle'])),
            JoinedChapters::fromXml(self::chapterXml(['00:00:03.000000000' => 'Late'])),
        ], [0.0, 10.026]);

        self::assertSame([
            ['00:00:00.000000000', 'Opening'],
            ['00:00:05.000000000', 'Middle'],
            ['00:00:10.026000000', 'Part 2'],
            ['00:00:13.026000000', 'Late'],
        ], self::listed($xml));
    }

    /** Both parts cut from one file repeat the chapter UIDs, which mkvmerge would merge into one chapter. */
    public function testTheSameChaptersInTwoPartsAreKeptTwice(): void
    {
        $same = JoinedChapters::fromXml(self::chapterXml(['00:00:00.000000000' => 'Opening', '00:00:05.000000000' => 'Middle']));

        $xml = JoinedChapters::xml([$same, $same], [0.0, 3600.5]);

        self::assertSame([
            ['00:00:00.000000000', 'Opening'],
            ['00:00:05.000000000', 'Middle'],
            ['01:00:00.500000000', 'Opening'],
            ['01:00:05.500000000', 'Middle'],
        ], self::listed($xml));
        self::assertStringNotContainsString('ChapterUID', $xml);
    }

    /** An MP4's first audio frame can put its first chapter a moment in, which still marks the start. */
    public function testAChapterWithinASecondMarksTheStart(): void
    {
        $xml = JoinedChapters::xml([
            JoinedChapters::fromNames([['start' => 0.021, 'title' => 'A & B']]),
            JoinedChapters::fromNames([['start' => 1.5, 'title' => '']]),
        ], [0.0, 10.0]);

        self::assertSame([
            ['00:00:00.021000000', 'A &amp; B'],
            ['00:00:10.000000000', 'Part 2'],
            ['00:00:11.500000000', ''],
        ], self::listed($xml));
    }

    public function testPartOneStartsAtZeroAndAPartWithoutChaptersGetsOne(): void
    {
        $xml = JoinedChapters::xml([[], JoinedChapters::fromNames([['start' => 0.0, 'title' => 'Two']]), []], [0.021, 10.0, 20.0]);

        self::assertSame([
            ['00:00:00.000000000', 'Part 1'],
            ['00:00:10.000000000', 'Two'],
            ['00:00:20.000000000', 'Part 3'],
        ], self::listed($xml));
    }

    /** A chapter past its part's end would stand before the next part's chapters. */
    public function testAChapterPastThePartsEndIsLeftOut(): void
    {
        $xml = JoinedChapters::xml([JoinedChapters::fromNames([['start' => 0.0, 'title' => 'One'], ['start' => 12.0, 'title' => 'Past']]), []], [0.0, 10.0]);

        self::assertSame([['00:00:00.000000000', 'One'], ['00:00:10.000000000', 'Part 2']], self::listed($xml));
    }

    public function testNestedChaptersAndEveryLanguageMoveWithTheirChapter(): void
    {
        $xml = '<Chapters><EditionEntry><EditionFlagDefault>0</EditionFlagDefault><ChapterAtom><ChapterTimeStart>00:00:09.000000000</ChapterTimeStart></ChapterAtom></EditionEntry>'
            . '<EditionEntry><EditionFlagDefault>1</EditionFlagDefault><ChapterAtom><ChapterUID>1</ChapterUID><ChapterTimeStart>00:00:00.000000000</ChapterTimeStart><ChapterTimeEnd>00:00:04.000000000</ChapterTimeEnd>'
            . '<ChapterDisplay><ChapterString>One</ChapterString><ChapterLanguage>eng</ChapterLanguage></ChapterDisplay><ChapterDisplay><ChapterString>Un</ChapterString><ChapterLanguage>fre</ChapterLanguage></ChapterDisplay>'
            . '<ChapterAtom><ChapterTimeStart>00:00:02.000000000</ChapterTimeStart></ChapterAtom></ChapterAtom></EditionEntry></Chapters>';
        $chapters = JoinedChapters::fromXml($xml);

        self::assertCount(1, $chapters, 'the default edition has one chapter of its own');
        $joined = JoinedChapters::xml([[], $chapters], [0.0, 60.0]);

        self::assertStringContainsString('<ChapterTimeStart>00:01:00.000000000</ChapterTimeStart><ChapterTimeEnd>00:01:04.000000000</ChapterTimeEnd>', $joined);
        self::assertStringContainsString('<ChapterAtom><ChapterTimeStart>00:01:02.000000000</ChapterTimeStart></ChapterAtom>', $joined);
        self::assertStringContainsString('<ChapterLanguage>fre</ChapterLanguage>', $joined);
        self::assertSame('Part 1', self::listed($joined)[0][1]);
    }

    public function testTheStartsOfAnAppendedFileAreReadInOrder(): void
    {
        self::assertSame([0.021, 10.048], JoinedChapters::startsIn("\xEF\xBB\xBF" . self::chapterXml(['00:00:10.048000000' => 'Part 2', '00:00:00.021000000' => 'Part 1'])));
        self::assertSame([], JoinedChapters::startsIn(''));
    }

    /** @param array<string, string> $chapters */
    private static function chapterXml(array $chapters): string
    {
        $atoms = '';
        foreach ($chapters as $start => $title) {
            $atoms .= "    <ChapterAtom>\n      <ChapterUID>94783</ChapterUID>\n      <ChapterTimeStart>{$start}</ChapterTimeStart>\n"
                . "      <ChapterDisplay>\n        <ChapterString>{$title}</ChapterString>\n        <ChapterLanguage>eng</ChapterLanguage>\n      </ChapterDisplay>\n    </ChapterAtom>\n";
        }

        return "<?xml version=\"1.0\"?>\n<Chapters>\n  <EditionEntry>\n    <EditionFlagDefault>0</EditionFlagDefault>\n    <EditionUID>60</EditionUID>\n{$atoms}  </EditionEntry>\n</Chapters>\n";
    }

    /** @return list<array{string, string}> */
    private static function listed(string $xml): array
    {
        preg_match_all('~<ChapterTimeStart>([^<]*)</ChapterTimeStart>.*?<ChapterString>([^<]*)</ChapterString>~s', $xml, $matches, PREG_SET_ORDER);

        return array_map(static fn(array $match): array => [$match[1], $match[2]], $matches);
    }
}
