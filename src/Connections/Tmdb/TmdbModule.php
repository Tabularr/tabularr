<?php

declare(strict_types=1);

namespace App\Connections\Tmdb;

use App\Connections\Registry\ApiKeyLocation;
use App\Connections\Registry\ApiKeyUse;
use App\Connections\Registry\ConnectionModule;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionScanWeights;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ProviderProjectKeys;
use App\Core\Utils\SettingsPath;

/**
 * The TMDB adapter's connection type, a metadata provider on the internet.
 *
 * The type is `themoviedb` rather than `tmdb`, because `tmdb` is an id scheme in files that
 * `ConnectionTypeMustNotBeSwitchedOnRule` reads, and a type literal there is a type switch.
 */
final class TmdbModule implements ConnectionModule
{
    public const string TYPE = 'themoviedb';

    public const string BASE_URL = 'https://api.themoviedb.org/3';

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
                'TMDB',
                443,
                'tmdb',
                null,
                // A large library's first scan of 2026-11-17 passed its titles through TMDB in 57 min 1 s.
                // A deep scan of the lab's large copy sent 1 request a movie and 3.42 a series.
                scanWeights: new ConnectionScanWeights(plainScan: 2, update: 6, deepUpdate: 6, rereadMediaInfo: 2, baseline: 4, titleMicroseconds: 45_000, seriesTitleMicroseconds: 174_000, recheckRequestsPerSeries: 3.42),
                apiKeyUse: ProviderProjectKeys::theMovieDb() === '' ? ApiKeyUse::Required : ApiKeyUse::Optional,
                metadataDescription: 'Original language, original titles, summaries, taglines, collections, countries, release dates, certification, genres, and ratings come from TMDB, found by the IDs the other sources hold or by a search. Its posters, backdrops, and cast fill a title no other source has them for.',
                updateDescription: 'TMDB data is fetched again for every movie and series in scope, with no file discovery or MediaInfo. Nothing runs when no TMDB connection is enabled.',
                updateTaskKey: '2522e26c',
                updateTaskIcon: 'fa-clapperboard',
                fixedBaseUrl: self::BASE_URL,
                attributionLogo: 'tmdb',
                titlePages: ['movie' => 'https://www.themoviedb.org/movie/{id}', 'series' => 'https://www.themoviedb.org/tv/{id}'],
                // Each section of TMDB's edit page has an address of its own, the edit page's
                // own address with the section named in `active_nav_item`.
                editPages: [
                    'movie'  => [
                        'main'  => 'https://www.themoviedb.org/movie/{id}/edit',
                        'names' => 'https://www.themoviedb.org/movie/{id}/edit?active_nav_item=alternative_titles',
                        'facts' => 'https://www.themoviedb.org/movie/{id}/edit?active_nav_item=primary_facts',
                        'ids'   => 'https://www.themoviedb.org/movie/{id}/edit?active_nav_item=external_ids',
                    ],
                    'series' => [
                        'main'           => 'https://www.themoviedb.org/tv/{id}/edit',
                        'names'          => 'https://www.themoviedb.org/tv/{id}/edit?active_nav_item=alternative_titles',
                        'facts'          => 'https://www.themoviedb.org/tv/{id}/edit?active_nav_item=primary_facts',
                        'episode_groups' => 'https://www.themoviedb.org/tv/{id}/edit?active_nav_item=episode_groups',
                        'ids'            => 'https://www.themoviedb.org/tv/{id}/edit?active_nav_item=external_ids',
                        'ratings'        => 'https://www.themoviedb.org/tv/{id}/edit?active_nav_item=content_ratings',
                        'seasons'        => 'https://www.themoviedb.org/tv/{id}/edit?active_nav_item=seasons',
                    ],
                ],
                apiKeyLocation: new ApiKeyLocation(SettingsPath::of('Settings', 'API'), 'https://www.themoviedb.org/settings/api'),
                providerFieldsNotGiven: [
                    'title' => ['eidr_id', 'box_office_us', 'default_order_kind', 'order_randomized', 'slug', 'airs_days', 'airs_time'],
                    'entry' => ['airs_before_season', 'airs_before_episode', 'airs_after_season', 'is_movie'],
                ],
                // TMDB keeps no official lists, lists no trailers, awards, or source works, names only
                // its Facebook, Instagram, and Twitter accounts, and credits a series' creators alone.
                // See TmdbTitleDetails.
                detailFieldsNotGiven: ['lists', 'trailers', 'awards', 'based_on', 'official_site', 'youtube', 'reddit', 'tiktok', 'showrunners', 'executive_producers', 'hosts'],
                keepsDetails: true,
                stillsHandedOn: true,
                searchPages: ['movie' => 'https://www.themoviedb.org/search/movie?query={query}', 'series' => 'https://www.themoviedb.org/search/tv?query={query}'],
                // TMDB answers 401 to a person who is not signed in, with a sign-in link that does
                // not come back to the add page, while its sign-in page with `redirect` does.
                addPages: ['movie' => 'https://www.themoviedb.org/login?redirect=%2Fmovie%2Fnew', 'series' => 'https://www.themoviedb.org/login?redirect=%2Ftv%2Fnew'],
                // TMDB has no page of its own for a new episode group, which the Episode Groups
                // section of a series' edit page holds.
                seasonsPage: 'https://www.themoviedb.org/tv/{id}/edit?active_nav_item=episode_groups',
                // The External IDs section of TMDB's edit page has a TheTVDB ID field for a show
                // and none for a movie, as TMDB's API reference lists them, checked 2026-12-05.
                takesIds: ['movie' => ['imdb'], 'series' => ['tvdb', 'imdb']],
            ),
        ];
    }

    public static function services(): array
    {
        return [
            TmdbArtwork::class,
            TmdbConnectionTester::class,
            TmdbTitles::class,
            TmdbEpisodes::class,
        ];
    }
}
