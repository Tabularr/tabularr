<?php

declare(strict_types=1);

namespace App\Connections\Tvdb;

use App\Config\Model\MediaKind;
use App\Core\Utils\Cast;
use App\Library\TitleNames\TitleName;
use App\Library\TitleNames\TitleNameKind;
use App\MetadataProvider\Details\DetailRole;
use App\MetadataProvider\Details\LinkSite;
use App\MetadataProvider\Details\MetadataProviderTitleDetails;
use App\MetadataProvider\Details\ProviderAward;
use App\MetadataProvider\Details\ProviderInspiration;
use App\MetadataProvider\Details\ProviderRelease;
use App\MetadataProvider\Details\ProviderTrailer;
use App\MetadataProvider\Models\MetadataProviderCredit;

/**
 * Reads the Detailed fields of a TheTVDB title from the extended record {@see TvdbTitleMapper}
 * reads the title from, so they cost no request of their own.
 *
 * A movie's `releases` name a country by its alpha-3 code, or `global` for a release everywhere,
 * which keeps no country. The other names are the record's name, its name translations, and its
 * aliases, each with its language and with the type `translation` or `alias`, in the order
 * {@see TvdbTitleMapper} lists them for the matcher. A link must be an http or https address, so
 * a trailer or a work without one keeps no link, and a trailer without one is left out. The four
 * {@see DetailRole} roles come from `characters`, which a series answers only in the long record,
 * so they are read only from a fetch that asked the people.
 */
final class TvdbTitleDetails
{
    /** The `country` of a release TheTVDB lists for every country at once. */
    private const string WORLDWIDE = 'global';

    /**
     * @param array<array-key, mixed> $record The answer's `data`.
     * @param string $title The title in the asked language, which the other names leave out.
     * @param bool $people Whether the fetch asked the people, so the record carries its characters.
     */
    public static function read(array $record, MediaKind $kind, string $title, bool $people): MetadataProviderTitleDetails
    {
        $movie = $kind === MediaKind::Movie;

        return new MetadataProviderTitleDetails(
            releases: $movie ? self::releases($record) : [],
            otherNames: self::otherNames($record, $title),
            trailers: self::trailers($record),
            awards: $movie ? self::awards($record) : [],
            inspirations: $movie ? self::inspirations($record) : [],
            links: self::links($record),
            people: $people ? self::people($record) : [],
        );
    }

    /**
     * @param array<array-key, mixed> $record
     * @return list<ProviderRelease>
     */
    private static function releases(array $record): array
    {
        $releases = [];
        foreach (Cast::toList($record['releases'] ?? null) as $entry) {
            $row = Cast::toStringKeyedArray($entry);
            $date = trim(Cast::toString($row['date'] ?? null));
            $country = strtolower(trim(Cast::toString($row['country'] ?? null)));
            $code = $country === self::WORLDWIDE ? '' : TvdbCountries::alpha2($country);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || ($code === '' && $country !== self::WORLDWIDE)) {
                continue;
            }
            $releases[] = new ProviderRelease($code, $date, null, trim(Cast::toString($row['detail'] ?? null)));
        }

        return $releases;
    }

    /**
     * @param array<array-key, mixed> $record
     * @return list<TitleName>
     */
    private static function otherNames(array $record, string $title): array
    {
        $names = [new TitleName(TitleNameKind::Original, trim(Cast::toString($record['name'] ?? null)))];
        foreach (Cast::toList(Cast::toStringKeyedArray($record['translations'] ?? null)['nameTranslations'] ?? null) as $entry) {
            $row = Cast::toStringKeyedArray($entry);
            $type = ($row['isAlias'] ?? false) === true ? 'alias' : 'translation';
            $names[] = new TitleName(TitleNameKind::Alternate, Cast::toString($row['name'] ?? null), self::language($row['language'] ?? null), null, $type);
        }
        foreach (Cast::toList($record['aliases'] ?? null) as $entry) {
            $row = Cast::toStringKeyedArray($entry);
            $names[] = new TitleName(TitleNameKind::Alternate, Cast::toString($row['name'] ?? null), self::language($row['language'] ?? null), null, 'alias');
        }

        return TitleName::distinct($names, $title);
    }

    /**
     * @param array<array-key, mixed> $record
     * @return list<ProviderTrailer>
     */
    private static function trailers(array $record): array
    {
        $trailers = [];
        foreach (Cast::toList($record['trailers'] ?? null) as $entry) {
            $row = Cast::toStringKeyedArray($entry);
            $url = self::address($row['url'] ?? null);
            if ($url !== '') {
                $trailers[] = new ProviderTrailer(trim(Cast::toString($row['name'] ?? null)), $url, self::language($row['language'] ?? null) ?? '');
            }
        }

        return $trailers;
    }

    /**
     * @param array<array-key, mixed> $record
     * @return list<ProviderAward>
     */
    private static function awards(array $record): array
    {
        $awards = [];
        foreach (Cast::toList($record['awards'] ?? null) as $entry) {
            $row = Cast::toStringKeyedArray($entry);
            $name = trim(Cast::toString($row['name'] ?? null));
            if ($name === '') {
                continue;
            }
            $year = Cast::toInt($row['year'] ?? null);
            $awards[] = new ProviderAward($name, trim(Cast::toString($row['category'] ?? null)), $year > 0 ? $year : null, ($row['isWinner'] ?? false) === true);
        }

        return $awards;
    }

    /**
     * @param array<array-key, mixed> $record
     * @return list<ProviderInspiration>
     */
    private static function inspirations(array $record): array
    {
        $works = [];
        foreach (Cast::toList($record['inspirations'] ?? null) as $entry) {
            $row = Cast::toStringKeyedArray($entry);
            $kind = trim(Cast::toString($row['type_name'] ?? null));
            if ($kind !== '') {
                $works[] = new ProviderInspiration($kind, self::address($row['url'] ?? null));
            }
        }

        return $works;
    }

    /**
     * The first address of each site the record's `remoteIds` name.
     *
     * @param array<array-key, mixed> $record
     * @return array<value-of<LinkSite>, string>
     */
    private static function links(array $record): array
    {
        $links = [];
        foreach (Cast::toList($record['remoteIds'] ?? null) as $entry) {
            $row = Cast::toStringKeyedArray($entry);
            $site = LinkSite::fromTvdbSource(Cast::toString($row['sourceName'] ?? null));
            $link = $site?->link(Cast::toString($row['id'] ?? null)) ?? '';
            if ($site !== null && $link !== '' && !isset($links[$site->value])) {
                $links[$site->value] = $link;
            }
        }

        return $links;
    }

    /**
     * The people of the four roles, in TheTVDB's sort order, each once a role. A character of one
     * episode is left out, as {@see TvdbTitleMapper::credits()} leaves out a guest.
     *
     * @param array<array-key, mixed> $record
     * @return list<MetadataProviderCredit>
     */
    private static function people(array $record): array
    {
        $rows = array_values(array_filter(
            array_map(Cast::toStringKeyedArray(...), Cast::toList($record['characters'] ?? null)),
            static fn(array $row): bool => Cast::toInt($row['episodeId'] ?? null) === 0,
        ));
        usort($rows, static fn(array $a, array $b): int => [Cast::toInt($a['sort'] ?? null), Cast::toInt($a['id'] ?? null)] <=> [Cast::toInt($b['sort'] ?? null), Cast::toInt($b['id'] ?? null)]);

        $people = [];
        foreach ($rows as $row) {
            $role = DetailRole::fromTvdbPeopleType(Cast::toString($row['peopleType'] ?? null));
            $id = Cast::toInt($row['peopleId'] ?? null);
            $name = trim(Cast::toString($row['personName'] ?? null));
            if ($role === null || $id < 1 || $name === '' || isset($people[$role->value . ':' . $id])) {
                continue;
            }
            $photo = TvdbArtwork::path($row['personImgURL'] ?? null);
            $people[$role->value . ':' . $id] = new MetadataProviderCredit((string) $id, $name, $role->value, '', $photo !== '' ? $photo : TvdbArtwork::path($row['image'] ?? null));
        }

        return array_values($people);
    }

    /** A language code TheTVDB answered, in lower case, or null for none. */
    private static function language(mixed $value): ?string
    {
        $code = strtolower(trim(Cast::toString($value)));

        return preg_match('/^[a-z]{2,3}$/', $code) === 1 ? $code : null;
    }

    /** An http or https address, or '' for anything else. */
    private static function address(mixed $value): string
    {
        $url = trim(Cast::toString($value));

        return mb_strlen($url) <= 2000 && preg_match('~^https?://[^\s"<>]+$~i', $url) === 1 ? $url : '';
    }
}
