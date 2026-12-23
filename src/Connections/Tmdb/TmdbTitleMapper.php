<?php

declare(strict_types=1);

namespace App\Connections\Tmdb;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderCandidate;
use App\MetadataProvider\Models\MetadataProviderCompanyRole;
use App\MetadataProvider\Models\MetadataProviderCredit;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Models\MetadataProviderTitleFacts;
use App\MetadataProvider\Models\MetadataProviderTitleLinks;
use App\MetadataProvider\Models\SeriesType;

/**
 * Reads TMDB's v3 answers into the metadata provider models.
 *
 * A series answers from `/tv/{id}` and a movie from `/movie/{id}`, each with the appends
 * {@see appendsFor()} names. The two differ in field names: `name` against `title`,
 * `first_air_date` against `release_date`, `content_ratings` against `release_dates`, and
 * alternate titles under `results` against `titles`.
 *
 * A series' `credits` list the cast of its latest season. `aggregate_credits` lists every season
 * and was 548 KB for a long series against 20 KB, measured 2026-11-13, so it is not asked.
 */
final class TmdbTitleMapper
{
    /** TMDB's series statuses, in the app's vocabulary that Sonarr's values use. */
    private const array SERIES_STATUS = [
        'Returning Series' => 'continuing',
        'Ended'            => 'ended',
        'Canceled'         => 'ended',
        'In Production'    => 'upcoming',
        'Planned'          => 'upcoming',
        'Pilot'            => 'upcoming',
    ];

    /** TMDB's movie statuses, in the app's vocabulary that Radarr's values use. */
    private const array MOVIE_STATUS = [
        'Released'        => 'released',
        'Post Production' => 'announced',
        'In Production'   => 'announced',
        'Planned'         => 'announced',
        'Rumored'         => 'announced',
    ];

    /** The release type TMDB numbers a theatrical release, whose certification is preferred. */
    private const int THEATRICAL_RELEASE = 3;

    /** The crew jobs that become a credit, in the roles the Plex sync writes. */
    private const array CREW_JOB_ROLES = [
        'Director' => 'director',
        'Producer' => 'producer',
    ];

    /** The crew department whose every job is a writer's credit. */
    private const string WRITING_DEPARTMENT = 'Writing';

    /**
     * What a network's id starts with in the companies a Detailed connection keeps. TMDB numbers its
     * networks and its companies apart, so network 49 and company 49 are two records, and the
     * prefix keeps them from sharing one row of `metadataprovider_companies`.
     */
    public const string NETWORK_ID_PREFIX = 'network-';

    /** An image path as TMDB answers one, which its image host serves under a size. */
    private const string IMAGE_PATH_PATTERN = '/^\/[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)$/';

    /** The path segment TMDB uses for a kind, or null for a kind it does not hold. */
    public static function segment(MediaKind $kind): ?string
    {
        return match ($kind) {
            MediaKind::Series => 'tv',
            MediaKind::Movie  => 'movie',
            default           => null,
        };
    }

    /**
     * The `append_to_response` a title fetch asks for, so one request answers every field, with
     * the credits only when the caller wants them. With `$episodeLengths` a series brings its first
     * season along, whose episodes give its runtime, for a caller that reads no episodes itself.
     */
    public static function appendsFor(MediaKind $kind, bool $credits = false, bool $details = false, bool $episodeLengths = false): string
    {
        return ($kind === MediaKind::Series
            ? 'external_ids,alternative_titles,content_ratings,episode_groups' . ($episodeLengths ? ',season/1' : '')
            : 'external_ids,alternative_titles,release_dates') . ($credits ? ',credits' : '') . ($details ? ',keywords' : '');
    }

    /** An image path TMDB answered, or '' for anything its image host would not serve. */
    public static function imagePath(mixed $value): string
    {
        $path = trim(Cast::toString($value));

        return preg_match(self::IMAGE_PATH_PATTERN, $path) === 1 ? $path : '';
    }

    /** @param array<array-key, mixed> $answer */
    public static function title(array $answer, MediaKind $kind, string $certificationCountry, bool $detailed = false): MetadataProviderTitle
    {
        $series = $kind === MediaKind::Series;
        $id = self::idOf($answer['id'] ?? null);
        $externalIds = Cast::toStringKeyedArray($answer['external_ids'] ?? null);
        $date = self::date($answer[$series ? 'first_air_date' : 'release_date'] ?? null);

        $ids = [ExternalIdScheme::Tmdb->value => $id];
        $tvdb = self::idOf($externalIds['tvdb_id'] ?? null);
        if ($series && $tvdb !== '') {
            $ids[ExternalIdScheme::Tvdb->value] = $tvdb;
        }
        $imdb = trim(Cast::toString($externalIds['imdb_id'] ?? $answer['imdb_id'] ?? null));
        if (preg_match('/^tt\d+$/', $imdb) === 1) {
            $ids[ExternalIdScheme::Imdb->value] = $imdb;
        }

        // Many series answer `episode_run_time` as an empty list. The last aired episode of the same
        // answer never gives the runtime, because a finale is often twice as long as the others.
        $runtime = $series
            ? Cast::toInt(Cast::toList($answer['episode_run_time'] ?? null)[0] ?? null)
            : Cast::toInt($answer['runtime'] ?? null);
        $ofEpisodes = $series ? TmdbEpisodeMapper::usualLength($answer) : null;
        $votes = Cast::toInt($answer['vote_count'] ?? null);
        $alternates = Cast::toStringKeyedArray($answer['alternative_titles'] ?? null);
        $studios = Cast::toList($answer[$series ? 'networks' : 'production_companies'] ?? null);

        return new MetadataProviderTitle(
            $id,
            $kind,
            trim(Cast::toString($answer[$series ? 'name' : 'title'] ?? null)),
            trim(Cast::toString($answer[$series ? 'original_name' : 'original_title'] ?? null)),
            $date === null ? null : (int) substr($date, 0, 4),
            strtolower(trim(Cast::toString($answer['original_language'] ?? null))),
            self::strings($answer['origin_country'] ?? null),
            self::field(Cast::toList($answer['spoken_languages'] ?? null), 'iso_639_1'),
            array_values(array_unique(self::field(Cast::toList($alternates[$series ? 'results' : 'titles'] ?? null), 'title'))),
            $ids,
            $date,
            ($series ? self::SERIES_STATUS : self::MOVIE_STATUS)[Cast::toString($answer['status'] ?? null)] ?? '',
            $ofEpisodes ?? ($runtime > 0 ? $runtime * 60.0 : null),
            $series
                ? self::seriesCertification($answer, $certificationCountry)
                : self::movieCertification($answer, $certificationCountry),
            self::field(Cast::toList($answer['genres'] ?? null), 'name'),
            self::field($studios, 'name')[0] ?? '',
            $votes > 0 ? Cast::toFloat($answer['vote_average'] ?? null) : null,
            $series ? TmdbEpisodeMapper::orders($answer) : [],
            $series ? TmdbEpisodeMapper::seasonNumbers($answer) : [],
            self::imagePath($answer['poster_path'] ?? null),
            self::imagePath($answer['backdrop_path'] ?? null),
            array_key_exists('credits', $answer) ? self::credits(Cast::toStringKeyedArray($answer['credits'])) : null,
            $series ? TmdbEpisodeMapper::seasonEpisodeCounts($answer) : [],
            overview: trim(Cast::toString($answer['overview'] ?? null)),
            tagline: trim(Cast::toString($answer['tagline'] ?? null)),
            episodeOrdersWhole: !$series || is_array(Cast::toStringKeyedArray($answer['episode_groups'] ?? null)['results'] ?? null),
            collection: $series ? '' : trim(Cast::toString(Cast::toStringKeyedArray($answer['belongs_to_collection'] ?? null)['name'] ?? null)),
            facts: self::facts($answer, $series),
            details: TmdbTitleDetails::read($answer, $kind, trim(Cast::toString($answer[$series ? 'name' : 'title'] ?? null))),
            links: $detailed ? self::links($answer, $series) : null,
        );
    }

    /**
     * What a connection that keeps Detailed keeps of the answer: the keywords, which a series
     * sends under `keywords.results` and a movie under `keywords.keywords`, the production
     * companies and a series' networks, whose ids start with {@see NETWORK_ID_PREFIX}, and the
     * rating of every country. A movie's ratings are the certifications of its release dates, once
     * for each country and rating. TMDB keeps no official lists, so it sends none.
     *
     * @param array<array-key, mixed> $answer
     */
    public static function links(array $answer, bool $series): MetadataProviderTitleLinks
    {
        $keywords = [];
        $words = Cast::toStringKeyedArray($answer['keywords'] ?? null);
        foreach (Cast::toList($words[$series ? 'results' : 'keywords'] ?? null) as $word) {
            $row = Cast::toStringKeyedArray($word);
            $id = self::idOf($row['id'] ?? null);
            $name = trim(Cast::toString($row['name'] ?? null));
            if ($id !== '' && $name !== '') {
                $keywords[$id] = ['id' => $id, 'name' => $name, 'category' => ''];
            }
        }

        $companies = [];
        $roles = $series
            ? ['networks' => MetadataProviderCompanyRole::Network, 'production_companies' => MetadataProviderCompanyRole::Production]
            : ['production_companies' => MetadataProviderCompanyRole::Production];
        foreach ($roles as $key => $role) {
            foreach (Cast::toList($answer[$key] ?? null) as $company) {
                $row = Cast::toStringKeyedArray($company);
                $id = self::idOf($row['id'] ?? null);
                $name = trim(Cast::toString($row['name'] ?? null));
                if ($id !== '' && $name !== '') {
                    $companies[$id . ':' . $role->value] = [
                        'id'      => $role === MetadataProviderCompanyRole::Network ? self::NETWORK_ID_PREFIX . $id : $id,
                        'name'    => $name,
                        'country' => self::countryCode($row['origin_country'] ?? null),
                        'role'    => $role,
                    ];
                }
            }
        }

        // A rating keeps the descriptors of every release of its country that carries it, each
        // once in the order TMDB first sends them, because a premiere and a later home release
        // rated again can each name other ones.
        $descriptors = [];
        $byCountry = Cast::toList(Cast::toStringKeyedArray($answer[$series ? 'content_ratings' : 'release_dates'] ?? null)['results'] ?? null);
        foreach ($byCountry as $entry) {
            $row = Cast::toStringKeyedArray($entry);
            $country = self::countryCode($row['iso_3166_1'] ?? null);
            $releases = $series ? [$row] : array_map(Cast::toStringKeyedArray(...), Cast::toList($row['release_dates'] ?? null));
            foreach ($releases as $release) {
                $rating = trim(Cast::toString($release[$series ? 'rating' : 'certification'] ?? null));
                if ($country === '' || $rating === '') {
                    continue;
                }
                $key = $country . "\0" . $rating;
                $descriptors[$key] ??= ['country' => $country, 'rating' => $rating, 'names' => []];
                foreach (self::strings($release['descriptors'] ?? null) as $name) {
                    $descriptors[$key]['names'][$name] = $name;
                }
            }
        }
        $ratings = array_map(
            static fn(array $rating): array => ['country' => $rating['country'], 'rating' => $rating['rating'], 'description' => implode(', ', $rating['names'])],
            array_values($descriptors),
        );

        return new MetadataProviderTitleLinks(array_values($keywords), array_values($companies), $ratings);
    }

    /** A country code as TMDB sends one, in capitals, or '' for anything that is not two letters. */
    private static function countryCode(mixed $value): string
    {
        $code = strtoupper(trim(Cast::toString($value)));

        return preg_match('/\A[A-Z]{2}\z/', $code) === 1 ? $code : '';
    }

    /**
     * The small facts of a title answer that the media table shows. A series answers its networks,
     * seasons, kind, production state, air dates, and softcore flag, and a movie its collection id,
     * budget, revenue, and video flag. A budget or revenue of 0 is TMDB's way of saying it holds
     * none, so it is no value.
     *
     * @param array<array-key, mixed> $answer
     */
    public static function facts(array $answer, bool $series): MetadataProviderTitleFacts
    {
        $externalIds = Cast::toStringKeyedArray($answer['external_ids'] ?? null);
        $wikidata = trim(Cast::toString($externalIds['wikidata_id'] ?? null));
        $votes = Cast::toIntOrNull($answer['vote_count'] ?? null);
        $next = Cast::toStringKeyedArray($answer['next_episode_to_air'] ?? null);
        $countries = array_values(array_unique(array_map(strtoupper(...), self::field(Cast::toList($answer['production_countries'] ?? null), 'iso_3166_1'))));
        if (!$series) {
            return new MetadataProviderTitleFacts(
                voteCount: $votes !== null && $votes >= 0 ? $votes : null,
                wikidataId: preg_match('/^Q\d+$/', $wikidata) === 1 ? $wikidata : '',
                productionCountries: $countries,
                homepage: self::homepage($answer['homepage'] ?? null),
                adult: self::flag($answer['adult'] ?? null),
                collectionId: self::positive(Cast::toStringKeyedArray($answer['belongs_to_collection'] ?? null)['id'] ?? null),
                budget: self::positive($answer['budget'] ?? null),
                boxOffice: self::positive($answer['revenue'] ?? null),
                video: self::flag($answer['video'] ?? null),
            );
        }
        $seasons = Cast::toIntOrNull($answer['number_of_seasons'] ?? null);

        return new MetadataProviderTitleFacts(
            networks: array_values(array_unique(self::field(Cast::toList($answer['networks'] ?? null), 'name'))),
            voteCount: $votes !== null && $votes >= 0 ? $votes : null,
            wikidataId: preg_match('/^Q\d+$/', $wikidata) === 1 ? $wikidata : '',
            seasonCount: $seasons !== null && $seasons >= 0 ? $seasons : null,
            seriesType: SeriesType::fromTmdb(Cast::toString($answer['type'] ?? null)),
            inProduction: self::flag($answer['in_production'] ?? null),
            lastAirDate: self::date($answer['last_air_date'] ?? null),
            nextAirDate: self::date($next['air_date'] ?? null),
            nextSeasonNumber: $next === [] ? null : Cast::toIntOrNull($next['season_number'] ?? null),
            nextEpisodeNumber: $next === [] ? null : self::positive($next['episode_number'] ?? null),
            productionCountries: $countries,
            homepage: self::homepage($answer['homepage'] ?? null),
            adult: self::flag($answer['adult'] ?? null),
            softcore: self::flag($answer['softcore'] ?? null),
        );
    }

    /** A website address TMDB answered, or '' for anything that is not an absolute http or https address. */
    public static function homepage(mixed $value): string
    {
        $address = trim(Cast::toString($value));

        return preg_match('#^https?://[^\s/?\#]+[^\s]*$#i', $address) === 1 && strlen($address) <= 2048 ? $address : '';
    }

    /** A flag TMDB answered as true or false, or null when it answered no flag. */
    public static function flag(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }

    /** A whole number above 0, or null for anything else. */
    private static function positive(mixed $value): ?int
    {
        $number = Cast::toIntOrNull($value);

        return $number !== null && $number > 0 ? $number : null;
    }

    /**
     * The actors in billing order up to the cast limit, then the directors, writers and
     * producers. A person who plays two characters keeps the first billing and both characters,
     * as the Plex sync does.
     *
     * @param array<string, mixed> $credits
     * @return list<MetadataProviderCredit>
     */
    public static function credits(array $credits): array
    {
        $cast = array_map(Cast::toStringKeyedArray(...), Cast::toList($credits['cast'] ?? null));
        usort($cast, static fn(array $a, array $b): int => Cast::toInt($a['order'] ?? null) <=> Cast::toInt($b['order'] ?? null));

        /** @var array<string, MetadataProviderCredit> $byKey */
        $byKey = [];
        $actors = 0;
        foreach ($cast as $member) {
            $id = self::idOf($member['id'] ?? null);
            $name = trim(Cast::toString($member['name'] ?? null));
            if ($id === '' || $name === '') {
                continue;
            }
            $character = trim(Cast::toString($member['character'] ?? null));
            $known = $byKey['actor:' . $id] ?? null;
            if ($known !== null) {
                if ($character !== '') {
                    $joined = $known->character === '' ? $character : $known->character . ' / ' . $character;
                    $byKey['actor:' . $id] = new MetadataProviderCredit($id, $known->name, 'actor', $joined, $known->photoPath);
                }
                continue;
            }
            if ($actors >= SettingsRegistry::METADATA_PROVIDER_CAST_LIMIT) {
                continue;
            }
            $actors++;
            $byKey['actor:' . $id] = new MetadataProviderCredit($id, $name, 'actor', $character, self::imagePath($member['profile_path'] ?? null));
        }

        foreach (Cast::toList($credits['crew'] ?? null) as $entry) {
            $member = Cast::toStringKeyedArray($entry);
            $role = self::crewRole($member);
            $id = self::idOf($member['id'] ?? null);
            $name = trim(Cast::toString($member['name'] ?? null));
            if ($role === null || $id === '' || $name === '' || isset($byKey[$role . ':' . $id])) {
                continue;
            }
            $byKey[$role . ':' . $id] = new MetadataProviderCredit($id, $name, $role, '', self::imagePath($member['profile_path'] ?? null));
        }

        return array_values($byKey);
    }

    /**
     * The credit role a crew member's job gives, or null for a job that is no credit.
     *
     * @param array<string, mixed> $member
     */
    public static function crewRole(array $member): ?string
    {
        return Cast::toString($member['department'] ?? null) === self::WRITING_DEPARTMENT
            ? 'writer'
            : (self::CREW_JOB_ROLES[Cast::toString($member['job'] ?? null)] ?? null);
    }

    /**
     * The first result of a `/find` answer for the kind, or an empty string.
     *
     * @param array<array-key, mixed> $answer
     */
    public static function foundId(array $answer, MediaKind $kind): string
    {
        $results = Cast::toList($answer[$kind === MediaKind::Series ? 'tv_results' : 'movie_results'] ?? null);
        $first = Cast::toStringKeyedArray($results[0] ?? null);

        return self::idOf($first['id'] ?? null);
    }

    /**
     * The candidates of a `/search` answer.
     *
     * @param array<array-key, mixed> $answer
     * @return list<MetadataProviderCandidate>
     */
    public static function candidates(array $answer, MediaKind $kind): array
    {
        $series = $kind === MediaKind::Series;
        $candidates = [];
        foreach (Cast::toList($answer['results'] ?? null) as $result) {
            $row = Cast::toStringKeyedArray($result);
            $id = self::idOf($row['id'] ?? null);
            if ($id === '') {
                continue;
            }
            $date = self::date($row[$series ? 'first_air_date' : 'release_date'] ?? null);
            $candidates[] = new MetadataProviderCandidate(
                $id,
                $kind,
                trim(Cast::toString($row[$series ? 'name' : 'title'] ?? null)),
                trim(Cast::toString($row[$series ? 'original_name' : 'original_title'] ?? null)),
                $date === null ? null : (int) substr($date, 0, 4),
                strtolower(trim(Cast::toString($row['original_language'] ?? null))),
                trim(Cast::toString($row['poster_path'] ?? null)),
                trim(Cast::toString($row['overview'] ?? null)),
            );
        }

        return $candidates;
    }

    /**
     * The ids on one page of a change feed.
     *
     * @param array<array-key, mixed> $answer
     * @return list<string>
     */
    public static function changedIds(array $answer): array
    {
        $ids = [];
        foreach (Cast::toList($answer['results'] ?? null) as $result) {
            $id = self::idOf(Cast::toStringKeyedArray($result)['id'] ?? null);
            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** @param array<array-key, mixed> $answer */
    private static function seriesCertification(array $answer, string $country): string
    {
        foreach (Cast::toList(Cast::toStringKeyedArray($answer['content_ratings'] ?? null)['results'] ?? null) as $rating) {
            $row = Cast::toStringKeyedArray($rating);
            if (strcasecmp(Cast::toString($row['iso_3166_1'] ?? null), $country) === 0) {
                return trim(Cast::toString($row['rating'] ?? null));
            }
        }

        return '';
    }

    /**
     * The country's theatrical certification, else its first certification of any release.
     *
     * @param array<array-key, mixed> $answer
     */
    private static function movieCertification(array $answer, string $country): string
    {
        foreach (Cast::toList(Cast::toStringKeyedArray($answer['release_dates'] ?? null)['results'] ?? null) as $entry) {
            $row = Cast::toStringKeyedArray($entry);
            if (strcasecmp(Cast::toString($row['iso_3166_1'] ?? null), $country) !== 0) {
                continue;
            }
            $any = '';
            foreach (Cast::toList($row['release_dates'] ?? null) as $release) {
                $date = Cast::toStringKeyedArray($release);
                $certification = trim(Cast::toString($date['certification'] ?? null));
                if ($certification === '') {
                    continue;
                }
                if (Cast::toInt($date['type'] ?? null) === self::THEATRICAL_RELEASE) {
                    return $certification;
                }
                $any = $any === '' ? $certification : $any;
            }

            return $any;
        }

        return '';
    }

    private static function idOf(mixed $value): string
    {
        $id = Cast::toInt($value);

        return $id > 0 ? (string) $id : '';
    }

    private static function date(mixed $value): ?string
    {
        $date = trim(Cast::toString($value));

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        $out = [];
        foreach (Cast::toList($value) as $item) {
            $text = trim(Cast::toString($item));
            if ($text !== '') {
                $out[] = $text;
            }
        }

        return $out;
    }

    /**
     * One string field of each object in a list, blanks dropped.
     *
     * @param list<mixed> $items
     * @return list<string>
     */
    private static function field(array $items, string $key): array
    {
        $out = [];
        foreach ($items as $item) {
            $text = trim(Cast::toString(Cast::toStringKeyedArray($item)[$key] ?? null));
            if ($text !== '') {
                $out[] = $text;
            }
        }

        return $out;
    }
}
