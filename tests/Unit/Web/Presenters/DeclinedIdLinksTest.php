<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\DeclinedIdLinks;
use PHPUnit\Framework\TestCase;

/** The header chip of a provider a person marked a title as not on names the source of its id. */
final class DeclinedIdLinksTest extends TestCase
{
    public function testADeclinedProvidersIdIsMarkedAsTheMediaManagersAndLosesItsProviderDot(): void
    {
        $links = DeclinedIdLinks::mark(self::links(), ['tmdb' => 'TMDB'], 'Sonarr', ['tmdb' => '256480', 'tvdb' => '453455']);

        self::assertSame('Sonarr', $links[1]['named_by']);
        self::assertSame('TMDB', $links[1]['declined_label']);
        self::assertFalse($links[1]['provider_enabled']);
        self::assertSame('256480', $links[1]['id']);
        self::assertSame('', $links[0]['named_by'], 'A provider the person did not decline keeps its chip as it was.');
        self::assertTrue($links[0]['provider_enabled']);
    }

    public function testADeclinedProvidersIdNoMediaManagerNamesIsLeftOut(): void
    {
        $links = DeclinedIdLinks::mark(self::links(), ['tmdb' => 'TMDB'], 'Sonarr', ['tmdb' => '1', 'tvdb' => '453455']);

        self::assertSame(['tvdb', 'imdb'], array_column($links, 'key'));
        self::assertSame(['tvdb', 'imdb'], array_column(DeclinedIdLinks::mark(self::links(), ['tmdb' => 'TMDB'], '', []), 'key'));
    }

    public function testWithNoDeclineTheLinksStayAsTheyWere(): void
    {
        $links = DeclinedIdLinks::mark(self::links(), [], 'Sonarr', ['tmdb' => '256480']);

        self::assertSame(array_column(self::links(), 'id'), array_column($links, 'id'));
        self::assertSame(['', '', ''], array_column($links, 'named_by'));
    }

    /** @return list<array{key: string, label: string, id: string, url: string, in_links_chip: bool, logo: string, found_by: string, provider_enabled: bool}> */
    private static function links(): array
    {
        return [
            ['key' => 'tvdb', 'label' => 'TVDB', 'id' => '453455', 'url' => 'https://thetvdb.com/dereferrer/series/453455', 'in_links_chip' => false, 'logo' => 'tvdb', 'found_by' => '', 'provider_enabled' => true],
            ['key' => 'tmdb', 'label' => 'TMDB', 'id' => '256480', 'url' => 'https://www.themoviedb.org/tv/256480', 'in_links_chip' => false, 'logo' => 'tmdb', 'found_by' => '', 'provider_enabled' => true],
            ['key' => 'imdb', 'label' => 'IMDb', 'id' => 'tt10193026', 'url' => 'https://www.imdb.com/title/tt10193026/', 'in_links_chip' => false, 'logo' => 'imdb', 'found_by' => '', 'provider_enabled' => false],
        ];
    }
}
