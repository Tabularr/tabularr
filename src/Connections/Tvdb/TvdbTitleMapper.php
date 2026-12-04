<?php

declare(strict_types=1);

namespace App\Connections\Tvdb;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderCandidate;
use App\MetadataProvider\Models\MetadataProviderCompanyRole;
use App\MetadataProvider\Models\MetadataProviderCredit;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Models\MetadataProviderTitleFacts;
use App\MetadataProvider\Models\MetadataProviderTitleLinks;
use App\MetadataProvider\Models\TvdbSeasonType;

/**
 * Reads TheTVDB's v4 answers into the metadata provider models.
 *
 * A series answers from `/series/{id}/extended` and a movie from `/movies/{id}/extended`, each
 * with `meta=translations`. A record's `name` is its name in the original language, and the name
 * and plot in the requested language are its translations. A plot has no other language to fall
 * back to, so a title with none in the requested one keeps none. Languages and countries are ISO
 * 639-2 and ISO 3166-1 alpha-3 codes in lower case, such as `tgl` and `phl`. A language stays as
 * answered, and a country becomes the alpha-2 code the app and TMDB use. TheTVDB keeps no rating,
 * since its `score` only ranks popularity.
 *
 * The record's `image` is the poster TheTVDB chose, and its seasons carry their posters. A series
 * answers `artworks` and `characters` only without `short=true`, which a fetch asks only when it
 * wants the people, as {@see titleQuery()} says. A movie answers both either way.
 */
final class TvdbTitleMapper
{
    /** TheTVDB's series statuses, in the app's vocabulary that Sonarr's values use. */
    private const array SERIES_STATUS = [
        'Continuing' => 'continuing',
        'Ended'      => 'ended',
        'Upcoming'   => 'upcoming',
    ];

    /** The one movie status that means released. Every other, such as Announced, is not yet. */
    private const string MOVIE_RELEASED = 'Released';

    /** The artwork types of each kind's poster, backdrop and banner. */
    private const array ARTWORK_TYPES = [
        'series' => ['poster' => 2, 'backdrop' => 3, 'banner' => 1],
        'movie'  => ['poster' => 14, 'backdrop' => 15, 'banner' => 16],
    ];

    /** The `peopleType` of each role in the vocabulary the Plex sync writes. */
    private const array PEOPLE_ROLES = [
        'Actor'    => 'actor',
        'Director' => 'director',
        'Writer'   => 'writer',
        'Producer' => 'producer',
    ];

    /** The `sourceName` of the remote ids the app reads. */
    private const array REMOTE_SOURCES = [
        'IMDB'           => ExternalIdScheme::Imdb,
        'TheMovieDB.com' => ExternalIdScheme::Tmdb,
    ];

    /** The `sourceName` of the remote ids the media table shows, which no match reads. */
    private const string WIKIDATA_SOURCE = 'Wikidata';
    private const string EIDR_SOURCE = 'EIDR';

    /** The keys of `airsDays`, Sunday first, with the name a person reads for each. */
    private const array AIR_DAYS = [
        'sunday'    => 'Sunday',
        'monday'    => 'Monday',
        'tuesday'   => 'Tuesday',
        'wednesday' => 'Wednesday',
        'thursday'  => 'Thursday',
        'friday'    => 'Friday',
        'saturday'  => 'Saturday',
    ];

    /** The path segment TheTVDB uses for a kind, or null for a kind it does not hold. */
    public static function segment(MediaKind $kind): ?string
    {
        return match ($kind) {
            MediaKind::Series => 'series',
            MediaKind::Movie  => 'movies',
            default           => null,
        };
    }

    /**
     * The query a title fetch sends: the translations, so the title in the requested language
     * rides the one request. A series fetch that wants the people asks the whole record, which
     * adds the characters and the artwork, and any other asks the short record. A movie answers
     * both in the short record too.
     *
     * @return array<string, string>
     */
    public static function titleQuery(MediaKind $kind, bool $people = false): array
    {
        return ['meta' => 'translations', 'short' => $kind === MediaKind::Series && $people ? 'false' : 'true'];
    }

    /**
     * @param array<array-key, mixed> $record The answer's `data`.
     * @param string $language The ISO 639-2 code of the language the title is wanted in, such as `eng`.
     * @param string $certificationCountry The ISO 3166-1 alpha-3 code of the certification's country, such as `usa`.
     * @param bool $people Whether the fetch asked for the people, so the title carries its credits.
     * @param string|null $fetchedAt The UTC instant of the fetch, `Y-m-d H:i:s`, or null for now, which
     *        {@see facts()} compares the last air date with.
     */
    public static function title(array $record, MediaKind $kind, string $language, string $certificationCountry, bool $people = false, bool $detailed = false, ?string $fetchedAt = null): MetadataProviderTitle
    {
        $series = $kind === MediaKind::Series;
        $id = self::idOf($record['id'] ?? null);
        $translations = self::translations($record, 'nameTranslations', 'name');
        $originalLanguage = strtolower(trim(Cast::toString($record['originalLanguage'] ?? null)));
        $plots = self::translations($record, 'overviewTranslations', 'overview');
        $original = trim(Cast::toString($record['name'] ?? null));
        $date = self::date($series ? ($record['firstAired'] ?? null) : (Cast::toStringKeyedArray($record['first_release'] ?? null)['date'] ?? null));
        $year = Cast::toInt($record['year'] ?? null);

        $ids = [ExternalIdScheme::Tvdb->value => $id];
        foreach (Cast::toList($record['remoteIds'] ?? null) as $remote) {
            $row = Cast::toStringKeyedArray($remote);
            $scheme = self::REMOTE_SOURCES[Cast::toString($row['sourceName'] ?? null)] ?? null;
            $value = trim(Cast::toString($row['id'] ?? null));
            if ($scheme === ExternalIdScheme::Imdb && preg_match('/^tt\d+$/', $value) === 1) {
                $ids[$scheme->value] ??= $value;
            } elseif ($scheme === ExternalIdScheme::Tmdb && preg_match('/^[1-9]\d*$/', $value) === 1) {
                $ids[$scheme->value] ??= $value;
            }
        }

        $country = TvdbCountries::alpha2(Cast::toString($record['originalCountry'] ?? null));
        $runtime = Cast::toInt($record[$series ? 'averageRuntime' : 'runtime'] ?? null);
        $status = Cast::toString(Cast::toStringKeyedArray($record['status'] ?? null)['name'] ?? null);
        $types = self::ARTWORK_TYPES[$series ? 'series' : 'movie'];
        $artworks = array_map(Cast::toStringKeyedArray(...), Cast::toList($record['artworks'] ?? null));
        $poster = TvdbArtwork::path($record['image'] ?? null);

        return new MetadataProviderTitle(
            $id,
            $kind,
            $translations[$language] ?? $original,
            $original,
            $year > 0 ? $year : ($date === null ? null : (int) substr($date, 0, 4)),
            $originalLanguage,
            $country === '' ? [] : [$country],
            $series ? [] : self::strings($record['spoken_languages'] ?? null),
            self::alternateTitles($record),
            $ids,
            $date,
            $series ? (self::SERIES_STATUS[$status] ?? '') : ($status === '' ? '' : ($status === self::MOVIE_RELEASED ? 'released' : 'announced')),
            $runtime > 0 ? $runtime * 60.0 : null,
            self::certification($record, $certificationCountry),
            self::field(Cast::toList($record['genres'] ?? null), 'name'),
            $series ? self::network($record) : self::movieStudio($record),
            null,
            $series ? TvdbEpisodeMapper::orders($record) : [],
            $series ? TvdbEpisodeMapper::seasonNumbers($record) : [],
            $poster !== '' ? $poster : self::artwork($artworks, $types['poster'], [$language, '']),
            self::artwork($artworks, $types['backdrop'], ['', $language]),
            $people ? self::credits(Cast::toList($record['characters'] ?? null)) : null,
            [],
            self::artwork($artworks, $types['banner'], [$language, '']),
            trim(Cast::toString($record['slug'] ?? null)),
            $plots[$language] ?? ($language === $originalLanguage ? trim(Cast::toString($record['overview'] ?? null)) : ''),
            self::translations($record, 'overviewTranslations', 'tagline')[$language] ?? '',
            facts: self::facts($record, $series, $fetchedAt),
            details: TvdbTitleDetails::read($record, $kind, $translations[$language] ?? $original, $people),
            links: $detailed ? self::links($record, $series) : null,
        );
    }

    /**
     * What a connection that keeps Detailed keeps of the record, which the short record already
     * carries: the tags, which a series sends as `tags` and a movie as `tagOptions`, each with its
     * category; the companies, which a series lists with each one's type and a movie keys by role;
     * the rating of every country with its description; and the official lists, such as a
     * franchise. A list a person made, which is not marked `isOfficial`, is left out.
     *
     * @param array<array-key, mixed> $record
     */
    public static function links(array $record, bool $series): MetadataProviderTitleLinks
    {
        $keywords = [];
        foreach (Cast::toList($record[$series ? 'tags' : 'tagOptions'] ?? null) as $tag) {
            $row = Cast::toStringKeyedArray($tag);
            $id = self::positiveId($row['id'] ?? null);
            $name = trim(Cast::toString($row['name'] ?? null));
            if ($id !== '' && $name !== '') {
                $keywords[$id] = ['id' => $id, 'name' => $name, 'category' => trim(Cast::toString($row['tagName'] ?? null))];
            }
        }

        $companies = [];
        // A series sends its companies as a list, each with its type, and a movie sends them
        // grouped under their roles.
        $sent = $record['companies'] ?? null;
        $byRole = [];
        if (is_array($sent) && array_is_list($sent)) {
            foreach ($sent as $company) {
                $row = Cast::toStringKeyedArray($company);
                $byRole[] = [$row, MetadataProviderCompanyRole::fromTvdbTypeName(Cast::toString(Cast::toStringKeyedArray($row['companyType'] ?? null)['companyTypeName'] ?? null))];
            }
        } else {
            foreach (Cast::toStringKeyedArray($sent) as $key => $group) {
                $role = MetadataProviderCompanyRole::tryFrom($key);
                foreach (Cast::toList($group) as $company) {
                    $byRole[] = [Cast::toStringKeyedArray($company), $role];
                }
            }
        }
        foreach ($byRole as [$row, $role]) {
            $id = self::positiveId($row['id'] ?? null);
            $name = trim(Cast::toString($row['name'] ?? null));
            if ($role !== null && $id !== '' && $name !== '') {
                $companies[$id . ':' . $role->value] = ['id' => $id, 'name' => $name, 'country' => TvdbCountries::alpha2(Cast::toString($row['country'] ?? null)), 'role' => $role];
            }
        }

        $ratings = [];
        foreach (Cast::toList($record['contentRatings'] ?? null) as $rating) {
            $row = Cast::toStringKeyedArray($rating);
            $country = TvdbCountries::alpha2(Cast::toString($row['country'] ?? null));
            $name = trim(Cast::toString($row['name'] ?? null));
            if ($country !== '' && $name !== '') {
                $ratings[$country . "\0" . $name] ??= ['country' => $country, 'rating' => $name, 'description' => trim(Cast::toString($row['description'] ?? null))];
            }
        }

        $lists = [];
        foreach (Cast::toList($record['lists'] ?? null) as $list) {
            $row = Cast::toStringKeyedArray($list);
            $id = self::positiveId($row['id'] ?? null);
            $name = trim(Cast::toString($row['name'] ?? null));
            if (($row['isOfficial'] ?? false) === true && $id !== '' && $name !== '') {
                $lists[$id] = ['id' => $id, 'name' => $name];
            }
        }

        return new MetadataProviderTitleLinks(array_values($keywords), array_values($companies), array_values($ratings), array_values($lists));
    }

    /** A positive whole number TheTVDB sends as an id, as a string, or '' for anything else. */
    private static function positiveId(mixed $value): string
    {
        $id = trim(Cast::toString($value));

        return preg_match('/\A[1-9]\d*\z/', $id) === 1 ? $id : '';
    }

    /**
     * The small facts of a record that the media table shows. A series answers its networks, its
     * Wikidata and EIDR ids, its last and next air dates, the days and time it airs, its default
     * episode order, and whether TheTVDB trusts its own order. A movie answers its ids, budget, box
     * office, and production countries. TheTVDB answers money as text with cents, such as
     * `25000000.00`, and '' or 0 for none, and a date it does not know as ''.
     *
     * A series' `lastAired` is the air date of the last episode TheTVDB lists, which can be one
     * that has not aired yet, such as 2027-01-03 for The Simpsons on 2026-11-29. It is kept only once
     * that episode has aired, see {@see hasAired()}, so the column holds a day an episode aired or
     * nothing, and an episode that aired today in a country ahead of UTC shows at once.
     *
     * @param array<array-key, mixed> $record The answer's `data`.
     * @param string|null $fetchedAt The UTC instant of the fetch, `Y-m-d H:i:s`, or null for now.
     */
    public static function facts(array $record, bool $series, ?string $fetchedAt = null): MetadataProviderTitleFacts
    {
        $remote = [];
        foreach (Cast::toList($record['remoteIds'] ?? null) as $entry) {
            $row = Cast::toStringKeyedArray($entry);
            $source = Cast::toString($row['sourceName'] ?? null);
            $remote[$source] ??= trim(Cast::toString($row['id'] ?? null));
        }
        $wikidata = $remote[self::WIKIDATA_SOURCE] ?? '';
        $eidr = $remote[self::EIDR_SOURCE] ?? '';
        $wikidata = preg_match('/^Q\d+$/', $wikidata) === 1 ? $wikidata : '';
        $eidr = preg_match('#^10\.5240/[0-9A-F]{4}(-[0-9A-F]{4}){4}-[0-9A-Z]$#i', $eidr) === 1 ? strtoupper($eidr) : '';
        if (!$series) {
            $countries = [];
            foreach (Cast::toList($record['production_countries'] ?? null) as $entry) {
                $code = TvdbCountries::alpha2(Cast::toString(Cast::toStringKeyedArray($entry)['country'] ?? null));
                if ($code !== '') {
                    $countries[$code] = $code;
                }
            }

            return new MetadataProviderTitleFacts(
                wikidataId: $wikidata,
                eidrId: $eidr,
                productionCountries: array_values($countries),
                budget: self::money($record['budget'] ?? null),
                boxOffice: self::money($record['boxOffice'] ?? null),
                boxOfficeUs: self::money($record['boxOfficeUS'] ?? null),
            );
        }

        $networks = [];
        foreach (['originalNetwork', 'latestNetwork'] as $key) {
            $name = trim(Cast::toString(Cast::toStringKeyedArray($record[$key] ?? null)['name'] ?? null));
            if ($name !== '') {
                $networks[$name] = $name;
            }
        }
        $airs = Cast::toStringKeyedArray($record['airsDays'] ?? null);
        $days = [];
        foreach (self::AIR_DAYS as $key => $name) {
            if (($airs[$key] ?? null) === true) {
                $days[] = $name;
            }
        }
        $time = trim(Cast::toString($record['airsTime'] ?? null));
        $airsTime = preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time, $clock) === 1 ? sprintf('%02d:%s', (int) $clock[1], $clock[2]) : '';
        $randomized = $record['isOrderRandomized'] ?? null;

        return new MetadataProviderTitleFacts(
            networks: array_values($networks),
            wikidataId: $wikidata,
            eidrId: $eidr,
            lastAirDate: self::hasAired(self::date($record['lastAired'] ?? null), $airsTime, self::countryOf($record), $fetchedAt ?? DbClock::now()),
            nextAirDate: self::date($record['nextAired'] ?? null),
            defaultSeasonType: TvdbSeasonType::tryFrom(Cast::toInt($record['defaultSeasonType'] ?? null)),
            orderRandomized: is_bool($randomized) ? $randomized : null,
            airsDays: $days,
            airsTime: $airsTime,
        );
    }

    /**
     * The air date when the episode has aired by the instant of the fetch, else null.
     *
     * An episode airs on its date at its series' air time in the series' own country, which TheTVDB
     * names by the original network's country or the series' original country. A country of several
     * time zones airs first in the one furthest ahead of UTC, such as New York's for the United
     * States, so that zone's clock counts. A series with no air time counts from the start of the
     * day there, and one with no known country, or a country that lists no time zone, from the start
     * of the day in UTC, whatever its air time, because an air time without its country's clock names
     * no instant.
     *
     * @param string $airsTime `HH:MM`, or '' for none
     * @param string $country the ISO 3166-1 alpha-2 code, or '' for none
     * @param string $fetchedAt the UTC instant of the fetch, `Y-m-d H:i:s`
     */
    public static function hasAired(?string $date, string $airsTime, string $country, string $fetchedAt): ?string
    {
        if ($date === null) {
            return null;
        }
        $utc = new \DateTimeZone('UTC');
        $fetched = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $fetchedAt, $utc);
        // An air time is a clock of the series' country, so without the country's time zone it names no instant.
        $zone = self::firstZone($country, $date);
        $airs = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . ($airsTime !== '' && $zone !== null ? $airsTime : '00:00'), $zone ?? $utc);
        if ($fetched === false || $airs === false) {
            return strcmp($date, substr($fetchedAt, 0, 10)) <= 0 ? $date : null;
        }

        return $airs <= $fetched ? $date : null;
    }

    /**
     * The ISO 3166-1 alpha-2 code of the series' country, from its original network first, or ''.
     *
     * @param array<array-key, mixed> $record
     */
    private static function countryOf(array $record): string
    {
        $network = TvdbCountries::alpha2(Cast::toString(Cast::toStringKeyedArray($record['originalNetwork'] ?? null)['country'] ?? null));

        return $network !== '' ? $network : TvdbCountries::alpha2(Cast::toString($record['originalCountry'] ?? null));
    }

    /** The time zone of a country that is furthest ahead of UTC on that day, or null for a country with none. */
    private static function firstZone(string $country, string $date): ?\DateTimeZone
    {
        $names = $country === '' ? [] : \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, $country);
        $noon = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' 12:00', new \DateTimeZone('UTC'));
        $first = null;
        $ahead = null;
        foreach ($names as $name) {
            $zone = new \DateTimeZone($name);
            $offset = $zone->getOffset($noon === false ? new \DateTimeImmutable('now', $zone) : $noon);
            if ($ahead === null || $offset > $ahead) {
                [$first, $ahead] = [$zone, $offset];
            }
        }

        return $first;
    }

    /** An amount TheTVDB answered as text or a number, in whole dollars, or null for none. */
    private static function money(mixed $value): ?int
    {
        $amount = Cast::toFloatOrNull(is_string($value) ? str_replace(',', '', trim($value)) : $value);

        return $amount !== null && $amount >= 1.0 && $amount < 1.0e15 ? (int) round($amount) : null;
    }

    /**
     * The path of the best artwork of one type: in the first language of `$languages` that has
     * one, '' standing for an image with no language, then in any other, each by TheTVDB's score.
     *
     * @param list<array<string, mixed>> $artworks
     * @param list<string> $languages
     */
    public static function artwork(array $artworks, int $type, array $languages): string
    {
        $best = '';
        $bestRank = null;
        foreach ($artworks as $artwork) {
            $path = TvdbArtwork::path($artwork['image'] ?? null);
            if ($path === '' || Cast::toInt($artwork['type'] ?? null) !== $type) {
                continue;
            }
            $position = array_search(strtolower(trim(Cast::toString($artwork['language'] ?? null))), $languages, true);
            $rank = [$position === false ? count($languages) : $position, -Cast::toInt($artwork['score'] ?? null), Cast::toInt($artwork['id'] ?? null)];
            if ($bestRank === null || $rank < $bestRank) {
                $best = $path;
                $bestRank = $rank;
            }
        }

        return $best;
    }

    /**
     * The actors in TheTVDB's sort order up to the cast limit, then the directors, writers and
     * producers. A character credited to one episode is a guest and left out, and a person who
     * plays two characters keeps the first billing and both characters, as the Plex sync does.
     * The photo is the person's own, else the one of the character.
     *
     * @param list<mixed> $characters
     * @return list<MetadataProviderCredit>
     */
    public static function credits(array $characters): array
    {
        $rows = array_values(array_filter(
            array_map(Cast::toStringKeyedArray(...), $characters),
            static fn(array $row): bool => Cast::toInt($row['episodeId'] ?? null) === 0,
        ));
        usort($rows, static fn(array $a, array $b): int => [Cast::toInt($a['sort'] ?? null), Cast::toInt($a['id'] ?? null)] <=> [Cast::toInt($b['sort'] ?? null), Cast::toInt($b['id'] ?? null)]);

        /** @var array<string, MetadataProviderCredit> $byKey */
        $byKey = [];
        $actors = 0;
        foreach ([true, false] as $actorPass) {
            foreach ($rows as $row) {
                $role = self::PEOPLE_ROLES[Cast::toString($row['peopleType'] ?? null)] ?? null;
                $id = self::idOf($row['peopleId'] ?? null);
                $name = trim(Cast::toString($row['personName'] ?? null));
                if ($role === null || ($role === 'actor') !== $actorPass || $id === '' || $name === '') {
                    continue;
                }
                $character = $actorPass ? trim(Cast::toString($row['name'] ?? null)) : '';
                $known = $byKey[$role . ':' . $id] ?? null;
                if ($known !== null) {
                    if ($character !== '' && $known->character !== $character) {
                        $joined = $known->character === '' ? $character : $known->character . ' / ' . $character;
                        $byKey[$role . ':' . $id] = new MetadataProviderCredit($id, $known->name, $role, $joined, $known->photoPath);
                    }
                    continue;
                }
                if ($actorPass && $actors >= SettingsRegistry::METADATA_PROVIDER_CAST_LIMIT) {
                    continue;
                }
                $actors += $actorPass ? 1 : 0;
                $photo = TvdbArtwork::path($row['personImgURL'] ?? null);
                $byKey[$role . ':' . $id] = new MetadataProviderCredit($id, $name, $role, $character, $photo !== '' ? $photo : TvdbArtwork::path($row['image'] ?? null));
            }
        }

        return array_values($byKey);
    }

    /**
     * The id of the one record of the kind a `/search/remoteid` answer names, or '' when it
     * names none or several.
     *
     * @param array<array-key, mixed> $answer
     */
    public static function remoteIdMatch(array $answer, MediaKind $kind): string
    {
        $entity = $kind === MediaKind::Series ? 'series' : 'movie';
        $ids = [];
        foreach (Cast::toList($answer['data'] ?? null) as $result) {
            $id = self::idOf(Cast::toStringKeyedArray(Cast::toStringKeyedArray($result)[$entity] ?? null)['id'] ?? null);
            if ($id !== '') {
                $ids[$id] = true;
            }
        }

        return count($ids) === 1 ? (string) array_key_first($ids) : '';
    }

    /**
     * The candidates of a `/search` answer, each named in the requested language when the
     * search index holds that translation.
     *
     * @param array<array-key, mixed> $answer
     * @return list<MetadataProviderCandidate>
     */
    public static function candidates(array $answer, MediaKind $kind, string $language): array
    {
        $candidates = [];
        foreach (Cast::toList($answer['data'] ?? null) as $result) {
            $row = Cast::toStringKeyedArray($result);
            $id = self::idOf($row['tvdb_id'] ?? null);
            if ($id === '') {
                continue;
            }
            $original = trim(Cast::toString($row['name'] ?? null));
            $translated = trim(Cast::toString(Cast::toStringKeyedArray($row['translations'] ?? null)[$language] ?? null));
            $year = Cast::toInt($row['year'] ?? null);
            $candidates[] = new MetadataProviderCandidate(
                $id,
                $kind,
                $translated !== '' ? $translated : $original,
                $original,
                $year > 0 ? $year : null,
                strtolower(trim(Cast::toString($row['primary_language'] ?? null))),
                TvdbArtwork::path($row['image_url'] ?? null),
                self::searchOverview($row, $language),
                trim(Cast::toString($row['slug'] ?? null)),
            );
        }

        return $candidates;
    }

    /**
     * A search result's overview in the language asked for, else its own.
     *
     * @param array<string, mixed> $row
     */
    private static function searchOverview(array $row, string $language): string
    {
        $translated = trim(Cast::toString(Cast::toStringKeyedArray($row['overviews'] ?? null)[$language] ?? null));

        return $translated !== '' ? $translated : trim(Cast::toString($row['overview'] ?? null));
    }

    /**
     * One text of each translation in a record's list of them by language, aliases left out.
     *
     * @param array<array-key, mixed> $record
     * @return array<string, string>
     */
    private static function translations(array $record, string $list, string $key): array
    {
        $texts = [];
        foreach (Cast::toList(Cast::toStringKeyedArray($record['translations'] ?? null)[$list] ?? null) as $entry) {
            $row = Cast::toStringKeyedArray($entry);
            $language = strtolower(trim(Cast::toString($row['language'] ?? null)));
            $text = trim(Cast::toString($row[$key] ?? null));
            if ($language === '' || $text === '' || ($row['isAlias'] ?? false) === true) {
                continue;
            }
            $texts[$language] ??= $text;
        }

        return $texts;
    }

    /**
     * Every other name the record lists, its translations and aliases, without duplicates.
     *
     * @param array<array-key, mixed> $record
     * @return list<string>
     */
    private static function alternateTitles(array $record): array
    {
        $names = [];
        foreach (Cast::toList(Cast::toStringKeyedArray($record['translations'] ?? null)['nameTranslations'] ?? null) as $entry) {
            $names[] = trim(Cast::toString(Cast::toStringKeyedArray($entry)['name'] ?? null));
        }
        foreach (Cast::toList($record['aliases'] ?? null) as $alias) {
            $names[] = trim(Cast::toString(Cast::toStringKeyedArray($alias)['name'] ?? null));
        }

        return array_values(array_unique(array_filter($names, static fn(string $name): bool => $name !== '')));
    }

    /** @param array<array-key, mixed> $record */
    private static function certification(array $record, string $country): string
    {
        foreach (Cast::toList($record['contentRatings'] ?? null) as $rating) {
            $row = Cast::toStringKeyedArray($rating);
            if ($country !== '' && strcasecmp(Cast::toString($row['country'] ?? null), $country) === 0) {
                return trim(Cast::toString($row['name'] ?? null));
            }
        }

        return '';
    }

    /** @param array<array-key, mixed> $record */
    private static function network(array $record): string
    {
        foreach (['originalNetwork', 'latestNetwork'] as $key) {
            $name = trim(Cast::toString(Cast::toStringKeyedArray($record[$key] ?? null)['name'] ?? null));
            if ($name !== '') {
                return $name;
            }
        }

        return '';
    }

    /** @param array<array-key, mixed> $record */
    private static function movieStudio(array $record): string
    {
        $companies = Cast::toStringKeyedArray($record['companies'] ?? null);
        foreach (['studio', 'production'] as $role) {
            $name = self::field(Cast::toList($companies[$role] ?? null), 'name')[0] ?? '';
            if ($name !== '') {
                return $name;
            }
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
            $text = strtolower(trim(Cast::toString($item)));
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
