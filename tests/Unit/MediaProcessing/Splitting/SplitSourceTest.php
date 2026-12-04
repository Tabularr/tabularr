<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\MediaProcessing\Splitting\SplitSource;
use PHPUnit\Framework\TestCase;

/** Each part holds the chapters of its own stretch, counted from its own start. */
final class SplitSourceTest extends TestCase
{
    /** @param list<array{float, string}> $chapters */
    private static function source(array $chapters, bool $isMp4 = false, int $covers = 0): SplitSource
    {
        return new SplitSource(
            '/media/a.mkv',
            2700.0,
            array_fill(0, $covers, ['index' => 1, 'file' => null, 'name' => 'cover.jpg', 'mime' => 'image/jpeg', 'description' => '']),
            array_map(static fn(array $chapter): array => ['start' => $chapter[0], 'title' => $chapter[1]], $chapters),
            [],
            0,
            '0',
            $isMp4,
        );
    }

    public function testAPartTakesTheChaptersOfItsStretch(): void
    {
        $source = self::source([[0.0, 'Intro'], [90.0, 'Act 1'], [1300.0, 'Credits'], [1353.4, 'Intro'], [1440.0, 'Act 1']]);

        self::assertSame([
            ['start' => 0.0, 'end' => 90.0, 'title' => 'Intro'],
            ['start' => 90.0, 'end' => 1300.0, 'title' => 'Act 1'],
            ['start' => 1300.0, 'end' => 1353.4, 'title' => 'Credits'],
        ], $source->chaptersBetween(0.0, 1353.4));
        self::assertSame([
            ['start' => 0.0, 'end' => 86.6, 'title' => 'Intro'],
            ['start' => 86.6, 'end' => 1346.6, 'title' => 'Act 1'],
        ], self::rounded($source->chaptersBetween(1353.4, 2700.0)));
    }

    /** A chapter that runs over a cut is in both parts. */
    public function testAChapterOverACutIsInBothParts(): void
    {
        $source = self::source([[0.0, 'One'], [1000.0, 'Two']]);

        self::assertSame([['start' => 0.0, 'end' => 1000.0, 'title' => 'One'], ['start' => 1000.0, 'end' => 1350.0, 'title' => 'Two']], $source->chaptersBetween(0.0, 1350.0));
        self::assertSame([['start' => 0.0, 'end' => 1350.0, 'title' => 'Two']], $source->chaptersBetween(1350.0, 2700.0));
    }

    /** A cut lands on a keyframe beside the mark it was made at, and a moment of the next chapter is none of the part's own. */
    public function testARemainderBesideACutIsLeftOut(): void
    {
        $source = self::source([[0.0, 'One'], [1350.0, 'Two'], [2000.0, 'Three']]);

        self::assertSame([['start' => 0.0, 'end' => 1350.0, 'title' => 'One']], $source->chaptersBetween(0.0, 1350.4));
        self::assertSame(
            [['start' => 0.0, 'end' => 650.4, 'title' => 'Two'], ['start' => 650.4, 'end' => 1350.4, 'title' => 'Three']],
            self::rounded($source->chaptersBetween(1349.6, 2700.0)),
        );
    }

    /** An MP4's cover needs the second copy, and a Matroska file's is attached as it is cut. */
    public function testASecondPassIsForWhatTheMuxerCannotGive(): void
    {
        self::assertFalse(self::source([])->needsASecondPass());
        self::assertFalse(self::source([], covers: 1)->needsASecondPass());
        self::assertTrue(self::source([], isMp4: true, covers: 1)->needsASecondPass());
        self::assertTrue(self::source([[0.0, 'One']])->needsASecondPass());
    }

    /**
     * @param list<array{start: float, end: float, title: string}> $chapters
     * @return list<array{start: float, end: float, title: string}>
     */
    private static function rounded(array $chapters): array
    {
        return array_map(static fn(array $chapter): array => ['start' => round($chapter['start'], 3), 'end' => round($chapter['end'], 3), 'title' => $chapter['title']], $chapters);
    }
}
