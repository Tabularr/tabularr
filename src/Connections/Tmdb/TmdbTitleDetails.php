<?php

declare(strict_types=1);

namespace App\Connections\Tmdb;

use App\Config\Model\MediaKind;
use App\Core\Utils\Cast;
use App\Library\TitleNames\TitleName;
use App\Library\TitleNames\TitleNameKind;
use App\MetadataProvider\Details\DetailRole;
use App\MetadataProvider\Details\LinkSite;
use App\MetadataProvider\Details\MetadataProviderTitleDetails;
use App\MetadataProvider\Details\ProviderRelease;
use App\MetadataProvider\Details\ReleaseType;
use App\MetadataProvider\Models\MetadataProviderCredit;

/**
 * Reads the Detailed fields of a TMDB title from the answer {@see TmdbTitleMapper} reads the title
 * from, so they cost no request of their own.
 *
 * A movie's `release_dates` lists each country with its releases. An alternate title names its
 * country and a type such as `romanization`, and TMDB lists the same name once for each country it
 * is used in, so the countries of one name are joined into one row. `created_by` rides every series
 * answer, but its people are kept only in an answer that asks the credits, because that is a title
 * that takes provider credits.
 */
final class TmdbTitleDetails
{
    /** The `external_ids` key of each social account TMDB names. */
    private const array ACCOUNTS = [
        'facebook_id'  => LinkSite::Facebook,
        'instagram_id' => LinkSite::Instagram,
        'twitter_id'   => LinkSite::Twitter,
    ];

    /**
     * @param array<array-key, mixed> $answer
     * @param string $title The title the answer gives, which the other names leave out.
     */
    public static function read(array $answer, MediaKind $kind, string $title): MetadataProviderTitleDetails
    {
        $series = $kind === MediaKind::Series;

        return new MetadataProviderTitleDetails(
            releases: $series ? [] : self::releases($answer),
            otherNames: self::otherNames($answer, $series, $title),
            links: self::links(Cast::toStringKeyedArray($answer['external_ids'] ?? null)),
            people: $series && array_key_exists('credits', $answer) ? self::creators($answer) : [],
        );
    }

    /**
     * @param array<array-key, mixed> $answer
     * @return list<ProviderRelease>
     */
    private static function releases(array $answer): array
    {
        $releases = [];
        foreach (Cast::toList(Cast::toStringKeyedArray($answer['release_dates'] ?? null)['results'] ?? null) as $entry) {
            $country = Cast::toStringKeyedArray($entry);
            $code = strtoupper(trim(Cast::toString($country['iso_3166_1'] ?? null)));
            if (preg_match('/^[A-Z]{2}$/', $code) !== 1) {
                continue;
            }
            foreach (Cast::toList($country['release_dates'] ?? null) as $release) {
                $row = Cast::toStringKeyedArray($release);
                $date = substr(trim(Cast::toString($row['release_date'] ?? null)), 0, 10);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
                    continue;
                }
                $releases[] = new ProviderRelease(
                    $code,
                    $date,
                    ReleaseType::tryFrom(Cast::toInt($row['type'] ?? null)),
                    trim(Cast::toString($row['note'] ?? null)),
                    trim(Cast::toString($row['certification'] ?? null)),
                );
            }
        }

        return $releases;
    }

    /**
     * The original title, then each alternate with every country TMDB uses it in, in the order
     * TMDB first lists each.
     *
     * @param array<array-key, mixed> $answer
     * @return list<TitleName>
     */
    private static function otherNames(array $answer, bool $series, string $title): array
    {
        /** @var array<string, array{name: string, countries: list<string>, type: string}> $byName */
        $byName = [];
        $alternates = Cast::toStringKeyedArray($answer['alternative_titles'] ?? null)[$series ? 'results' : 'titles'] ?? null;
        foreach (Cast::toList($alternates) as $entry) {
            $row = Cast::toStringKeyedArray($entry);
            $name = trim(Cast::toString($row['title'] ?? null));
            if ($name === '') {
                continue;
            }
            $key = mb_strtolower($name);
            $byName[$key] ??= ['name' => $name, 'countries' => [], 'type' => ''];
            $country = strtoupper(trim(Cast::toString($row['iso_3166_1'] ?? null)));
            if (preg_match('/^[A-Z]{2}$/', $country) === 1 && !in_array($country, $byName[$key]['countries'], true)) {
                $byName[$key]['countries'][] = $country;
            }
            $type = trim(Cast::toString($row['type'] ?? null));
            $byName[$key]['type'] = $byName[$key]['type'] === '' ? $type : $byName[$key]['type'];
        }

        $names = [new TitleName(TitleNameKind::Original, trim(Cast::toString($answer[$series ? 'original_name' : 'original_title'] ?? null)))];
        foreach ($byName as $entry) {
            $names[] = new TitleName(TitleNameKind::Alternate, $entry['name'], null, implode(',', $entry['countries']), $entry['type']);
        }

        return TitleName::distinct($names, $title);
    }

    /**
     * @param array<string, mixed> $externalIds
     * @return array<value-of<LinkSite>, string>
     */
    private static function links(array $externalIds): array
    {
        $links = [];
        foreach (self::ACCOUNTS as $key => $site) {
            $link = $site->link(Cast::toString($externalIds[$key] ?? null));
            if ($link !== '') {
                $links[$site->value] = $link;
            }
        }

        return $links;
    }

    /**
     * @param array<array-key, mixed> $answer
     * @return list<MetadataProviderCredit>
     */
    private static function creators(array $answer): array
    {
        $people = [];
        foreach (Cast::toList($answer['created_by'] ?? null) as $entry) {
            $row = Cast::toStringKeyedArray($entry);
            $id = Cast::toInt($row['id'] ?? null);
            $name = trim(Cast::toString($row['name'] ?? null));
            if ($id < 1 || $name === '' || isset($people[$id])) {
                continue;
            }
            $people[$id] = new MetadataProviderCredit((string) $id, $name, DetailRole::Creator->value, '', TmdbTitleMapper::imagePath($row['profile_path'] ?? null));
        }

        return array_values($people);
    }
}
