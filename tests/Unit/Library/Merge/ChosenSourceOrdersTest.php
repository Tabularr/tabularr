<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Config\Model\MetadataSource;
use App\Library\Merge\ChosenSourceOrders;
use App\Library\MetadataChoices\ResolvedMetadataChoices;
use PHPUnit\Framework\TestCase;

/** The order each field of a title with metadata choices is picked in. */
final class ChosenSourceOrdersTest extends TestCase
{
    private const array MAIN = ['servarr', 'plex', 'thetvdb', 'themoviedb', 'mediainfo'];

    public function testAFirstSourceGoesAheadOfEveryFieldsOrderButTheIds(): void
    {
        $orders = ChosenSourceOrders::of($this->choices('themoviedb'), ['title', 'release_date', 'tmdb_id', 'imdb_id', 'musicbrainz_release_id'], self::MAIN, [
            'release_date' => ['servarr', 'plex', 'themoviedb', 'thetvdb', 'mediainfo'],
            'tmdb_id'      => ['plex', 'servarr', 'mediainfo', 'thetvdb', 'themoviedb'],
        ]);

        self::assertSame([
            'title'                  => ['themoviedb', 'servarr', 'plex', 'thetvdb', 'mediainfo'],
            'release_date'           => ['themoviedb', 'servarr', 'plex', 'thetvdb', 'mediainfo'],
            'tmdb_id'                => ['plex', 'servarr', 'mediainfo', 'thetvdb', 'themoviedb'],
            'imdb_id'                => self::MAIN,
            'musicbrainz_release_id' => self::MAIN,
        ], $orders);
    }

    public function testALanguagePutsTheProvidersFirstForTheTextAlone(): void
    {
        $orders = ChosenSourceOrders::of($this->choices(language: true), ['title', 'summary_id', 'tagline', 'genres_json', 'name', 'studio', 'certification', 'original_title'], self::MAIN);

        $text = ['thetvdb', 'themoviedb', 'servarr', 'plex', 'mediainfo'];
        self::assertSame([
            'title' => $text, 'summary_id' => $text, 'tagline' => $text, 'genres_json' => $text, 'name' => $text,
            'studio' => self::MAIN, 'certification' => self::MAIN, 'original_title' => self::MAIN,
        ], $orders);
    }

    public function testACountryPutsTheProvidersFirstForTheCertificationAlone(): void
    {
        self::assertSame(
            ['certification' => ['thetvdb', 'themoviedb', 'servarr', 'plex', 'mediainfo'], 'title' => self::MAIN],
            ChosenSourceOrders::of($this->choices(country: true), ['certification', 'title'], self::MAIN),
        );
    }

    /** A first source that is no provider gives the rest, and a first provider leads the text too. */
    public function testALanguageAndAFirstSourceStandTogether(): void
    {
        self::assertSame(
            ['title' => ['thetvdb', 'themoviedb', 'plex', 'servarr', 'mediainfo'], 'studio' => ['plex', 'servarr', 'thetvdb', 'themoviedb', 'mediainfo']],
            ChosenSourceOrders::of($this->choices('plex', language: true), ['title', 'studio'], self::MAIN),
        );
        self::assertSame(
            ['title' => ['themoviedb', 'thetvdb', 'servarr', 'plex', 'mediainfo']],
            ChosenSourceOrders::of($this->choices('themoviedb', language: true), ['title'], self::MAIN),
        );
    }

    public function testNoChoiceLeavesEveryOrder(): void
    {
        self::assertSame(['title' => self::MAIN], ChosenSourceOrders::of($this->choices(), ['title'], self::MAIN));
        self::assertFalse($this->choices()->ranksSources());
    }

    private function choices(?string $first = null, bool $language = false, bool $country = false): ResolvedMetadataChoices
    {
        return new ResolvedMetadataChoices($first === null ? null : MetadataSource::from($first), 'es-MX', $language, 'MX', $country, false);
    }
}
