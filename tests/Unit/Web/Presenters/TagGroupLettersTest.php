<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\TagGroupLetters;
use PHPUnit\Framework\TestCase;

/** Each group's letters are its own, so two groups of one color are told apart. */
final class TagGroupLettersTest extends TestCase
{
    public function testEachNameTakesItsShortestUnsharedStart(): void
    {
        self::assertSame(
            [1 => 'Ho', 2 => 'Subt', 3 => 'Subs', 4 => 'Qu'],
            TagGroupLetters::of([1 => 'Household', 2 => 'Subtitles', 3 => 'Subscriptions', 4 => 'Quality']),
        );
    }

    public function testNamesThatShareTheirWholeStartTakeANumber(): void
    {
        $letters = TagGroupLetters::of([1 => 'Release', 2 => 'Released', 3 => 'releases', 4 => 'Re']);

        self::assertCount(4, array_unique(array_map(mb_strtolower(...), $letters)), implode(', ', $letters));
        self::assertSame([], array_filter($letters, static fn(string $one): bool => $one === ''));
    }

    public function testLettersOfAnyAlphabetAreKeptWhole(): void
    {
        self::assertSame([7 => '映画', 8 => 'Üb'], TagGroupLetters::of([7 => '映画館', 8 => 'Übersetzung']));
    }
}
