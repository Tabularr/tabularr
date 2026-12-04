<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Library\Scanner\MediaPartParser;
use App\Library\Scanner\PartStack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The stack a part is in, and the name its joined file takes. */
final class PartStackTest extends TestCase
{
    /** The joined name is part 1's without the index, its word, and one separator. */
    #[DataProvider('joinedStems')]
    public function testTheJoinedStemDropsTheMarker(string $first, string $second, string $stem): void
    {
        self::assertSame($stem, self::stack($first, [$second])->joinedStem());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function joinedStems(): iterable
    {
        yield 'cd' => ['Movie (1999) - cd1.avi', 'Movie (1999) - cd2.avi', 'Movie (1999)'];
        yield 'pt' => ['Show (2020) - S01E05 - Title - pt1.mkv', 'Show (2020) - S01E05 - Title - pt2.mkv', 'Show (2020) - S01E05 - Title'];
        yield 'part with a space' => ['Movie (1999) - Part 1.mkv', 'Movie (1999) - Part 2.mkv', 'Movie (1999)'];
        yield 'disc' => ['Movie (1999) disc1.mkv', 'Movie (1999) disc2.mkv', 'Movie (1999)'];
        yield 'disk' => ['Movie (1999)_disk1.mkv', 'Movie (1999)_disk2.mkv', 'Movie (1999)'];
        yield 'dvd with a dot' => ['Movie.1999.dvd1.mkv', 'Movie.1999.dvd2.mkv', 'Movie.1999'];
        yield 'padded' => ['Movie - cd01.mkv', 'Movie - cd02.mkv', 'Movie'];
        yield 'letters' => ['Movie - parta.mkv', 'Movie - partb.mkv', 'Movie'];
        yield 'no separator' => ['Movie (1999)cd1.mkv', 'Movie (1999)cd2.mkv', 'Movie (1999)'];
        yield 'brackets' => ['Movie (1999) (CD1).avi', 'Movie (1999) (CD2).avi', 'Movie (1999)'];
        yield 'square brackets mid-name' => ['Movie [cd1] 720p.mkv', 'Movie [cd2] 720p.mkv', 'Movie 720p'];
        yield 'of 2' => ['Movie - Part 1 of 2.mkv', 'Movie - Part 2 of 2.mkv', 'Movie'];
        yield 'mid-name dash' => ['Movie (1999) - cd1 - 1080p.mkv', 'Movie (1999) - cd2 - 1080p.mkv', 'Movie (1999) - 1080p'];
        yield 'mid-name tag' => ['Movie (1999) - pt1 [1080p].mkv', 'Movie (1999) - pt2 [1080p].mkv', 'Movie (1999) [1080p]'];
        yield 'mid-name dots' => ['Movie.cd1.x264.avi', 'Movie.cd2.x264.avi', 'Movie.x264'];
        yield 'tag against the index' => ['Movie cd1[x264].avi', 'Movie cd2[x264].avi', 'Movie [x264]'];
        yield 'marker first' => ['cd1 - Movie.avi', 'cd2 - Movie.avi', 'Movie'];
        yield 'a word that ends a longer word' => ['Olin Depart1 (1977).mkv', 'Olin Depart2 (1977).mkv', 'Olin Depart (1977)'];
        yield 'nothing but the marker' => ['cd1.avi', 'cd2.avi', ''];
    }

    public function testEachPartIsNamedInPartOrder(): void
    {
        $stack = self::stack('Movie - cd2.mkv', ['Movie - cd3.mkv', 'Movie - cd1.mkv', 'Other.mkv', 'Movie - cd2.avi']);

        self::assertSame(2, $stack->part);
        self::assertSame([1 => ['Movie - cd1.mkv'], 2 => ['Movie - cd2.mkv'], 3 => ['Movie - cd3.mkv']], $stack->namesByPart);
        self::assertNull($stack->missingPart());
        self::assertFalse($stack->holdsOnePartTwice());
    }

    public function testAGapNamesTheFirstMissingPart(): void
    {
        self::assertSame(2, self::stack('Movie - cd1.mkv', ['Movie - cd3.mkv'])->missingPart());
        self::assertSame(1, self::stack('Movie - cd2.mkv', ['Movie - cd3.mkv'])->missingPart());
    }

    public function testADigitAndALetterCanNameOnePartTwice(): void
    {
        self::assertTrue(self::stack('Movie - cd1.mkv', ['Movie - cda.mkv', 'Movie - cd2.mkv'])->holdsOnePartTwice());
    }

    public function testANameThatStacksAtTwoPlacesIsInTwoStacks(): void
    {
        $stacks = (new MediaPartParser())->stacks(
            'Movie Part 1 - cd1.mkv',
            ['Movie Part 2 - cd1.mkv', 'Movie Part 1 - cd2.mkv'],
            MediaKind::Movie,
        );

        self::assertCount(2, $stacks);
    }

    public function testASongAndALoneFileAreInNoStack(): void
    {
        $parser = new MediaPartParser();

        self::assertSame([], $parser->stacks('Song Part 1.flac', ['Song Part 2.flac'], MediaKind::Music));
        self::assertSame([], $parser->stacks('Movie - cd1.mkv', ['Movie.mkv'], MediaKind::Movie));
    }

    /** @param list<string> $siblings */
    private static function stack(string $basename, array $siblings): PartStack
    {
        $stacks = (new MediaPartParser())->stacks($basename, $siblings, MediaKind::Movie);
        self::assertCount(1, $stacks);

        return $stacks[0];
    }
}
