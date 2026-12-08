<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Core\Utils\LanguageUtils;
use App\Library\Merge\UntranslatedText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a provider answers for a title, a season, or an episode it has no translation of. */
final class UntranslatedTextTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, string, bool}> */
    public static function titles(): iterable
    {
        yield 'the original name in another language' => ['葬送のフリーレン', '葬送のフリーレン', 'Japanese', 'de-DE', true];
        yield 'the original name in its own language' => ['葬送のフリーレン', '葬送のフリーレン', 'Japanese', 'ja', false];
        yield 'a translation' => ['Frieren', '葬送のフリーレン', 'Japanese', 'de', false];
        yield 'a region of the language' => ['Cidade de Deus', 'Cidade de Deus', 'Portuguese', 'pt-BR', false];
        yield 'Cantonese read in Chinese' => ['無間道', '無間道', 'Cantonese', 'zh-TW', false];
        yield 'Norwegian read in Bokmål' => ['Kon-Tiki', 'Kon-Tiki', 'Norwegian', 'nb', false];
        yield 'Bokmål read in Norwegian' => ['Kon-Tiki', 'Kon-Tiki', 'Norwegian Bokmål', 'no', false];
        yield 'no original language' => ['Show', 'Show', '', 'de', false];
        yield 'a tag that names no language' => ['Show', 'Show', 'English', 'qq', false];
        yield 'no title' => ['', '', 'English', 'de', false];
    }

    #[DataProvider('titles')]
    public function testATitle(string $title, string $original, string $originalLanguage, string $chosen, bool $expected): void
    {
        self::assertSame($expected, (new UntranslatedText(new LanguageUtils()))->isTitle($title, $original, $originalLanguage, $chosen));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function names(): iterable
    {
        foreach (['Episode 1', 'Folge 12', 'Jakso 3', 'Épisode 4', 'Серия 5', '第 6 話', '第7集', '8. epizoda', 'Staffel 1', '제9화'] as $numbered) {
            yield $numbered => [$numbered, true];
        }
        foreach (['Bitte Ruhe bewahren', '1:23:45', 'Chapter 1: The Mandalorian', 'Pilot', '99', ''] as $name) {
            yield $name === '' ? 'no name' : $name => [$name, false];
        }
    }

    #[DataProvider('names')]
    public function testAName(string $name, bool $expected): void
    {
        self::assertSame($expected, UntranslatedText::isName($name, false));
        self::assertFalse(UntranslatedText::isName($name, true), 'A name with a summary beside it is one a person wrote.');
    }

    public function testTheGivenSourcesGoLastInTheirOrder(): void
    {
        self::assertSame(['servarr', 'plex', 'thetvdb', 'themoviedb'], UntranslatedText::last(['thetvdb', 'themoviedb', 'servarr', 'plex'], ['themoviedb', 'thetvdb']));
        self::assertSame(['servarr'], UntranslatedText::last(['servarr'], []));
    }
}
