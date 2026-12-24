<?php

declare(strict_types=1);

namespace App\Connections\Tvdb;

use App\Connections\Registry\ApiKeyLocation;
use App\Connections\Registry\ApiKeyUse;
use App\Connections\Registry\ConnectionModule;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionScanWeights;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ProviderProjectKeys;
use App\Core\Utils\SettingsPath;

/**
 * The TheTVDB adapter's connection type, a metadata provider on the internet.
 *
 * The type is `thetvdb` rather than `tvdb`, because `tvdb` is an id scheme in files that
 * `ConnectionTypeMustNotBeSwitchedOnRule` reads, and a type literal there is a type switch.
 */
final class TvdbModule implements ConnectionModule
{
    public const string TYPE = 'thetvdb';

    public const string BASE_URL = 'https://api4.thetvdb.com/v4';

    /** The site TheTVDB's terms ask a direct link to wherever its data shows. */
    public const string SITE_URL = 'https://thetvdb.com';

    /**
     * The connection needs no key of its own when this build carries one, so a key the user
     * enters is an override. A build that carries none asks for one.
     */
    public static function descriptors(): array
    {
        return [
            new ConnectionTypeDescriptor(
                self::TYPE,
                ConnectionRole::MetadataProvider,
                'TVDB',
                443,
                'tvdb',
                null,
                // A large library's first scan of 2026-11-17 passed its titles through TheTVDB in 56 min 53 s.
                // A deep scan of the lab's large copy sent 1 request a movie and 3.67 a series.
                scanWeights: new ConnectionScanWeights(plainScan: 2, update: 6, deepUpdate: 6, rereadMediaInfo: 2, baseline: 4, titleMicroseconds: 63_000, seriesTitleMicroseconds: 123_000, recheckRequestsPerSeries: 3.67),
                apiKeyUse: ProviderProjectKeys::theTvdb() === '' ? ApiKeyUse::Required : ApiKeyUse::Optional,
                metadataDescription: 'Episode names, summaries, air dates, and runtimes in the order Sonarr numbers the files come from TVDB, with original language, original title, country, release dates, certification, genres, and network, found by the IDs the other sources hold or by a search.',
                updateDescription: 'TVDB data is fetched again for every movie and series in scope, with no file discovery or MediaInfo. Nothing runs when no TVDB connection is enabled.',
                updateTaskKey: '92a9f0b3',
                updateTaskIcon: 'fa-tv',
                fixedBaseUrl: self::BASE_URL,
                titlePages: ['movie' => self::SITE_URL . '/dereferrer/movie/{id}', 'series' => self::SITE_URL . '/dereferrer/series/{id}'],
                // The links TheTVDB's own title pages show: a series' edit and translation pages
                // by its id, a movie's by its slug. Names in other languages are translations
                // there, and every other kind of data is on the edit page, which asks for a
                // sign-in. A series' seasons are on its page, opened at the aired order.
                editPages: [
                    'movie'  => ['main' => self::SITE_URL . '/movies/{slug}/edit', 'names' => self::SITE_URL . '/movies/{slug}/translations'],
                    'series' => [
                        'main'    => self::SITE_URL . '/series/{id}/edit',
                        'names'   => self::SITE_URL . '/series/{id}/translate',
                        'seasons' => self::SITE_URL . '/dereferrer/series/{id}#seasons-official',
                    ],
                ],
                attributionUrl: self::SITE_URL,
                // TVDB's attribution terms name it TheTVDB, in the credit that links to its site.
                attributionName: 'TheTVDB',
                apiKeyLocation: new ApiKeyLocation(SettingsPath::of('Dashboard', 'API Keys'), self::SITE_URL . '/dashboard/account/apikey'),
                textNeedsOwnKey: true,
                fieldsNotGiven: ['collection'],
                providerFieldsNotGiven: [
                    'title'  => [
                        'vote_count', 'season_count', 'series_kind', 'in_production', 'next_season_number', 'next_episode_number',
                        'homepage', 'adult', 'softcore', 'collection_id', 'video', 'rating_tmdb', 'collection',
                    ],
                    'volume' => ['rating_tmdb'],
                    'entry'  => ['production_code', 'rating_tmdb', 'vote_count'],
                ],
                // A scan lane is a process, not a place TheTVDB's data shows, so it may go by
                // the short name beside TMDB. Every credit keeps the full name its terms ask.
                shortName: 'TVDB',
                keepsDetails: true,
                searchPages: ['movie' => self::SITE_URL . '/search?query={query}&menu%5Btype%5D=movie', 'series' => self::SITE_URL . '/search?query={query}&menu%5Btype%5D=series'],
                addPages: ['movie' => self::SITE_URL . '/movies/create', 'series' => self::SITE_URL . '/series/create'],
                // The series page opens on its seasons in the aired order with these fragments,
                // with each other order a tab beside it, and its edit page asks for a sign-in. A
                // fragment that names another order, such as `#seasons-dvd`, still opens the aired
                // order. A series whose slug is kept opens the page by its slug, which loads at
                // once, where the page of every season in one order, `/allseasons/{type}`, loads
                // slowly because TheTVDB does not cache it. Checked on 2026-12-03.
                seasonsPage: self::SITE_URL . '/dereferrer/series/{id}#seasons-official',
                slugSeasonsPage: self::SITE_URL . '/series/{slug}#seasons',
                // TheTVDB lists a TMDB and an IMDb ID for a movie and for a series alike, as its
                // title pages link them, checked 2026-12-05.
                takesIds: ['movie' => ['tmdb', 'imdb'], 'series' => ['tmdb', 'imdb']],
            ),
        ];
    }

    public static function services(): array
    {
        return [
            TvdbConnectionTester::class,
            TvdbTitles::class,
            TvdbEpisodes::class,
            TvdbArtwork::class,
        ];
    }
}
