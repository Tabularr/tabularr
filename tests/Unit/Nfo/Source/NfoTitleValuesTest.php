<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\Source;

use App\Core\Utils\CountryNames;
use App\Nfo\Source\NfoTitleValues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What an NFO file says, brought into the merge's words. */
final class NfoTitleValuesTest extends TestCase
{
    #[DataProvider('albumTypes')]
    public function testAnAlbumsTypeIsOneOfTheVocabularyOrNone(?string $text, ?string $expected): void
    {
        self::assertSame($expected, NfoTitleValues::albumType($text));
    }

    /** @return iterable<string, array{string|null, string|null}> */
    public static function albumTypes(): iterable
    {
        yield 'none' => [null, null];
        yield 'Lidarr' => ['Album', 'Album'];
        yield 'Kodi, with a secondary type' => ['album/live', 'Album'];
        yield 'the first that is known' => ['Bootleg / Compilation', 'Compilation'];
        yield 'one whose name holds a slash' => ['Mixtape/Street', 'Mixtape/Street'];
        yield 'no word for it' => ['Bootleg', null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('statuses')]
    public function testAStatusIsTheAppsWordOrNone(?string $text, ?string $expected, string $kind = 'movie'): void
    {
        self::assertSame($expected, NfoTitleValues::status($text, $kind));
    }

    /** @return iterable<string, array{string|null, string|null}> */
    public static function statuses(): iterable
    {
        yield 'Sonarr' => ['Continuing', 'continuing'];
        yield 'TMDB' => ['Returning Series', 'continuing'];
        yield 'Radarr' => ['inCinemas', 'inCinemas'];
        yield 'spaced' => ['In Cinemas', 'inCinemas'];
        yield 'both spellings' => ['Cancel' . 'led', 'ended'];
        yield 'movie' => ['Post Production', 'announced'];
        yield 'series' => ['Post Production', 'upcoming', 'series'];
        yield 'planned series' => ['Planned', 'upcoming', 'series'];
        yield 'running series' => ['Returning Series', 'continuing', 'series'];
        yield 'another word' => ['Paused', null];
        yield 'none' => [null, null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('certifications')]
    public function testACertificationIsTheCountrysElseThePlainOne(?string $json, string $country, ?string $expected): void
    {
        self::assertSame($expected, NfoTitleValues::certification($json, $country));
    }

    /** @return iterable<string, array{string|null, string, string|null}> */
    public static function certifications(): iterable
    {
        $both = '[{"country":null,"rating":"PG"},{"country":"US","rating":"R"},{"country":"Germany","rating":"FSK 16"}]';
        yield 'by code' => [$both, 'US', 'R'];
        yield 'by name' => [$both, 'de', 'FSK 16'];
        yield 'the plain one' => [$both, 'FR', 'PG'];
        yield 'no plain one' => ['[{"country":"Australia","rating":"MA"}]', 'US', null];
        yield 'no country known' => ['[{"country":"US","rating":"R"}]', '', null];
        yield 'not a list' => ['broken', 'US', null];
        yield 'none' => [null, 'US', null];
    }

    public function testCountriesAreCodesOnce(): void
    {
        self::assertSame('["US","GB","JP"]', NfoTitleValues::countries('["United States of America","USA","UK","jp","Atlantis",3]'));
        self::assertNull(NfoTitleValues::countries('["Atlantis"]'));
        self::assertNull(NfoTitleValues::countries(null));
    }

    public function testACountryIsFoundByItsCodeItsNameAndAnotherName(): void
    {
        foreach (['DE', 'de', 'Germany', 'germany', ' Germany '] as $text) {
            self::assertSame('DE', CountryNames::code($text), $text);
        }
        self::assertSame('CZ', CountryNames::code('Czech Republic'));
        self::assertSame('Germany', CountryNames::name('de'));
        self::assertNull(CountryNames::code(''));
        self::assertNull(CountryNames::name('ZZ'));
    }
}
