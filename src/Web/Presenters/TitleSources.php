<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\MediaServer\MediaServerService;
use App\Web\Config\DetailPanelLink;

/**
 * What a title's detail payload says about its sources, read the same way by the detail band
 * and the library band's peek card: the connections that hold the title, the ratings they
 * give it, its overview and genres, and the sites that know it.
 *
 * The media manager comes first and then each media server in catalog order, and every list
 * here keeps that order, so the first source with a value is the one shown.
 *
 * @phpstan-type Source = array{key: string, label: string, url: string, details: array<string, mixed>}
 * @phpstan-type Site = array{label: string, url: string, id: string, logo: string, found_by: string, chip: bool, entity: string, provider_enabled: bool, named_by: string, declined_label: string}
 */
final class TitleSources
{
    /** The line the Sources tab and the Overview show beside a source whose connection is off. */
    public const string CONNECTION_OFF_LINE = 'This connection is turned off, so its values are not used.';

    /**
     * The rating scales in the order the band shows them, with the suffix each prints and the
     * logo its tile shows.
     */
    private const array RATING_SCALES = [
        ['label' => 'IMDb', 'key' => 'rating_imdb', 'suffix' => '', 'logo' => 'imdb'],
        ['label' => 'TMDB', 'key' => 'rating_tmdb', 'suffix' => '', 'logo' => 'tmdb'],
        ['label' => 'RT Critics', 'key' => 'rating_rt_critic', 'suffix' => '%', 'logo' => 'rottentomatoes'],
        ['label' => 'RT Audience', 'key' => 'rating_rt_audience', 'suffix' => '%', 'logo' => 'rottentomatoes-audience'],
        ['label' => 'Metacritic', 'key' => 'rating_metacritic', 'suffix' => '', 'logo' => 'metacritic'],
    ];

    /**
     * The connections that hold the title and link to it, and are on, because the peek card shows
     * only what Tabularr uses.
     *
     * @param array<string, mixed> $detail the title or file payload of MediaTableService
     * @return list<Source>
     */
    public static function list(array $detail): array
    {
        $sources = [];
        /** @var array{available?: bool, in_use?: bool, url?: string, label?: string, type?: string} $managerLink */
        $managerLink = is_array($detail['media_manager_link'] ?? null) ? $detail['media_manager_link'] : [];
        if (!empty($managerLink['available']) && ($managerLink['in_use'] ?? true) && !empty($managerLink['url'])) {
            $label = trim(Cast::toString($managerLink['label'] ?? ''));
            /** @var array<string, mixed> $managerDetails */
            $managerDetails = is_array($detail['media_manager_details'] ?? null) ? $detail['media_manager_details'] : [];
            $sources[] = [
                'key' => strtolower(Cast::toString($managerLink['type'] ?? 'servarr')),
                'label' => $label !== '' ? $label : 'Media manager',
                'url' => Cast::toString($managerLink['url']),
                'details' => $managerDetails,
            ];
        }
        foreach (MediaServerService::cases() as $server) {
            /** @var array<string, mixed> $link */
            $link = is_array($detail[$server->value . '_link'] ?? null) ? $detail[$server->value . '_link'] : [];
            if (empty($link['available']) || ($link['in_use'] ?? true) === false || empty($link['url'])) {
                continue;
            }
            /** @var array<string, mixed> $serverDetails */
            $serverDetails = is_array($detail[$server->value . '_details'] ?? null) ? $detail[$server->value . '_details'] : [];
            $sources[] = [
                'key' => $server->value,
                'label' => $server->label(),
                'url' => Cast::toString($link['url']),
                'details' => $serverDetails,
            ];
        }

        return $sources;
    }

    /**
     * The first value each rating scale has across the sources, then each source's community
     * or audience score under the source's name. `logo` is a logo key, which
     * {@see Logo::exists()} confirms before a view draws it.
     *
     * @param list<Source> $sources
     * @return list<array{label: string, value: string, logo: string}>
     */
    public static function ratings(array $sources): array
    {
        $sources = array_values(array_filter($sources, self::inUse(...)));
        $ratings = [];
        foreach (self::RATING_SCALES as $scale) {
            foreach ($sources as $source) {
                $value = self::rating($source['details'][$scale['key']] ?? null);
                if ($value !== '') {
                    $ratings[] = ['label' => $scale['label'], 'value' => $value . $scale['suffix'], 'logo' => $scale['logo']];
                    break;
                }
            }
        }
        foreach ($sources as $source) {
            $community = self::rating($source['details']['rating_community'] ?? $source['details']['rating_audience'] ?? null);
            if ($community !== '') {
                $ratings[] = ['label' => $source['label'], 'value' => $community, 'logo' => $source['key']];
            }
        }

        return $ratings;
    }

    /** A nullable source rating, compact, with a real zero kept: `8.5`, `9`, `0`. */
    public static function rating(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return rtrim(rtrim(number_format(Cast::toFloat($value), 1, '.', ''), '0'), '.');
    }

    /**
     * The merged overview, or the first a source whose connection is in use holds while the merge
     * has none, or ''.
     *
     * @param list<Source> $sources
     */
    public static function overview(array $sources, string $merged = ''): string
    {
        foreach (self::overviews($sources, $merged) as $overview) {
            if ($overview['in_use']) {
                return $overview['summary'];
            }
        }

        return '';
    }

    /**
     * Whether a source's connection is on and not deleted, so Tabularr uses its values. A source
     * whose details do not say counts as in use.
     *
     * @param array<mixed> $source a source, whose `details` may hold `connection_in_use`
     */
    public static function inUse(array $source): bool
    {
        return !is_array($source['details'] ?? null) || ($source['details']['connection_in_use'] ?? true) !== false;
    }

    /**
     * Every source's overview, the one the merge picked first. A merged overview no listed source
     * holds is listed as Merged. `in_use` is false for a source whose connection is off, whose
     * overview the panel still shows and says is not used. `matched` is true for a metadata
     * provider that holds the title's record, which its toggle says with a Matched badge.
     *
     * @param list<array{key: string, label: string, details: array<string, mixed>, matched?: bool}> $sources
     * @return list<array{key: string, label: string, summary: string, in_use: bool, matched: bool}>
     */
    public static function overviews(array $sources, string $merged = ''): array
    {
        $merged = trim($merged);
        $picked = [];
        $others = [];
        foreach ($sources as $source) {
            $summary = trim(Cast::toString($source['details']['summary'] ?? ''));
            if ($summary === '') {
                continue;
            }
            $overview = ['key' => $source['key'], 'label' => $source['label'], 'summary' => $summary, 'in_use' => self::inUse($source), 'matched' => ($source['matched'] ?? false) === true];
            if ($summary === $merged && $picked === [] && $overview['in_use']) {
                $picked[] = $overview;
            } else {
                $others[] = $overview;
            }
        }
        if ($merged !== '' && $picked === []) {
            $picked[] = ['key' => 'merged', 'label' => 'Merged', 'summary' => $merged, 'in_use' => true, 'matched' => false];
        }

        return [...$picked, ...$others];
    }

    /**
     * The first source's genres that has any, from the text lists MediaDetailTextLists decodes.
     *
     * @param list<Source> $sources
     * @param array<string, array<string, list<string>>> $textLists
     * @return list<string>
     */
    public static function genres(array $sources, array $textLists): array
    {
        foreach ($sources as $source) {
            $listKey = MediaServerService::tryFrom($source['key']) === null ? 'media_manager' : $source['key'];
            $genres = $textLists[$listKey]['genres'] ?? [];
            if ($genres !== []) {
                return $genres;
            }
        }

        return [];
    }

    /**
     * The sites that know the title. `chip` marks TVDB, TMDB and IMDb, which the band shows as
     * chips, and an album's MusicBrainz release and artist follow the rest, also chips.
     * `provider_enabled` marks a site whose metadata provider has an enabled connection. A
     * MusicBrainz link carries no ID, which is too long to read, and names its `entity`, such
     * as Release, which tells its chip from the others under the same logo. `named_by` names the
     * media manager whose id a chip shows for a provider the person marked the title as not on,
     * whose label `declined_label` holds, and is '' on every other site.
     *
     * @param array<string, mixed> $detail
     * @return list<Site>
     */
    public static function sites(array $detail): array
    {
        /** @var list<array{key?: string, label?: string, id?: string, url?: string, in_links_chip?: bool, logo?: string, found_by?: string, provider_enabled?: bool, named_by?: string, declined_label?: string}> $externalLinks */
        $externalLinks = is_array($detail['external_links'] ?? null) ? $detail['external_links'] : [];
        $sites = [];
        foreach ($externalLinks as $externalLink) {
            $url = Cast::toString($externalLink['url'] ?? '');
            $label = Cast::toString($externalLink['label'] ?? '');
            if ($url === '' || $label === '') {
                continue;
            }
            $sites[] = [
                'label' => $label,
                'url' => $url,
                'id' => Cast::toString($externalLink['id'] ?? ''),
                'logo' => Cast::toString($externalLink['logo'] ?? ''),
                'found_by' => Cast::toString($externalLink['found_by'] ?? ''),
                'chip' => empty($externalLink['in_links_chip']),
                'entity' => '',
                'provider_enabled' => ($externalLink['provider_enabled'] ?? false) === true,
                'named_by' => Cast::toString($externalLink['named_by'] ?? ''),
                'declined_label' => Cast::toString($externalLink['declined_label'] ?? ''),
            ];
        }
        /** @var list<array{entity?: string, label?: string, id?: string, url?: string}> $musicBrainzLinks */
        $musicBrainzLinks = is_array($detail['musicbrainz_links'] ?? null) ? $detail['musicbrainz_links'] : [];
        foreach ($musicBrainzLinks as $link) {
            $url = Cast::toString($link['url'] ?? '');
            $label = Cast::toString($link['label'] ?? '');
            if ($url === '' || $label === '' || Cast::toString($link['entity'] ?? '') === 'release_group') {
                continue;
            }
            $sites[] = ['label' => 'MusicBrainz ' . $label, 'url' => $url, 'id' => '', 'logo' => DetailPanelLink::MUSICBRAINZ_LOGO, 'found_by' => '', 'chip' => true, 'entity' => $label, 'provider_enabled' => false, 'named_by' => '', 'declined_label' => ''];
        }

        return $sites;
    }
}
