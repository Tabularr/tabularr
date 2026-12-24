<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis\Language;

use App\MediaProcessing\Subtitles\Analysis\Language\NeighborSpellings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NeighborSpellingsTest extends TestCase
{
    /** @return array<string, array{string, list<string>, string}> the language, words it spells so, and its neighbor */
    public static function wordProvider(): array
    {
        return [
            'Danish beside Bokmål' => ['DA', ['arbejde', 'fløj', 'ringede', 'træet'], 'NB'],
            'Danish beside Nynorsk' => ['DA', ['vejret', 'højt', 'lavede'], 'NN'],
            'Bokmål beside Danish' => ['NB', ['katt', 'vann', 'steiner', 'høyt', 'boken', 'løper'], 'DA'],
            'Nynorsk beside Danish' => ['NN', ['gjekk', 'heile', 'veike'], 'DA'],
            'Croatian beside Serbian' => ['HR', ['cijelu', 'djevojčica', 'vjerovati', 'svijetu'], 'SR'],
            'Serbian beside Croatian' => ['SR', ['celu', 'devojčica', 'verovati', 'svetu', 'ovde'], 'HR'],
        ];
    }

    /** @param list<string> $words */
    #[DataProvider('wordProvider')]
    public function testAWordIsWrittenInTheLanguageThatSpellsItSo(string $language, array $words, string $neighbor): void
    {
        self::assertTrue(NeighborSpellings::separates($language, $neighbor));
        foreach ($words as $word) {
            self::assertTrue(NeighborSpellings::isWrittenIn($word, $language), $word);
            self::assertFalse(NeighborSpellings::isWrittenIn($word, $neighbor), $word);
        }
    }

    public function testAWordBothSpellAlikeCountsForNeither(): void
    {
        foreach (['DA', 'NB'] as $language) {
            self::assertFalse(NeighborSpellings::isWrittenIn('time', $language));
        }
        foreach (['HR', 'SR'] as $language) {
            self::assertFalse(NeighborSpellings::isWrittenIn('dobro', $language));
        }
    }

    public function testOnlyNeighborsWithADifferentSpellingAreSeparated(): void
    {
        self::assertFalse(NeighborSpellings::separates('NB', 'NN'));
        self::assertFalse(NeighborSpellings::separates('DA', 'HR'));
        self::assertFalse(NeighborSpellings::separates('EN', 'DE'));
        self::assertFalse(NeighborSpellings::separates('DA', 'DA'));
    }

    public function testOnlyNeighborsShareLines(): void
    {
        self::assertSame(['DA', 'NB', 'NN'], NeighborSpellings::sharingLinesWith('NN'));
        self::assertSame(['HR', 'SR'], NeighborSpellings::sharingLinesWith('SR'));
        self::assertSame(['ID', 'MS'], NeighborSpellings::sharingLinesWith('ID'));
        self::assertSame(['EN'], NeighborSpellings::sharingLinesWith('EN'));
    }
}
