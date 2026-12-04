<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\MediaServer\MediaServerService;
use App\MetadataProvider\Matching\TitleSimilarity;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderIdVerdict;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Models\MetadataProviderTitleSources;

/**
 * The ids a title's media manager holds in the schemes other than a provider's own, and what a
 * provider record's links say against them.
 *
 * A media manager identifies a series by its TheTVDB id and a movie by its TMDB id, so a
 * provider whose own scheme is that one stands on the manager's id unchecked. Every other
 * anchor may name another work, so the record a pass fetches is checked by its links, and a
 * record whose links confirm the title wins. See docs/METADATA_PROVIDERS.md "Which ID wins".
 */
final class MetadataProviderWitnesses
{
    /**
     * The manager's ids in the schemes other than the provider's own.
     *
     * @return array<value-of<ExternalIdScheme>, string>
     */
    public static function of(MetadataProviderTitleSources $sources, ExternalIdScheme $own): array
    {
        $ids = $sources->idsBySource[MetadataSource::SERVARR] ?? [];
        unset($ids[$own->value]);

        return $ids;
    }

    /**
     * The ids an anchor's record is judged by: the manager's, and for an NFO file's anchor also the
     * ids the media servers hold in the schemes the manager holds none in, because a file moves
     * nothing a server is sure of.
     *
     * @return array<string, string>
     */
    public static function against(MetadataProviderTitleSources $sources, ExternalIdScheme $own, MetadataProviderAnchor $anchor): array
    {
        $ids = self::of($sources, $own);
        foreach ($anchor->source === MetadataProviderAnchor::NFO_SOURCE ? $sources->idsBySource : [] as $held) {
            $ids += array_diff_key($held, [$own->value => true]);
        }

        return $ids;
    }

    /** Whether a provider of this scheme checks a fetched record of this kind against the manager's ids. */
    public static function checks(MediaKind $kind, ExternalIdScheme $own): bool
    {
        return match ($kind) {
            MediaKind::Series => $own !== ExternalIdScheme::Tvdb,
            MediaKind::Movie  => $own !== ExternalIdScheme::Tmdb,
            default           => false,
        };
    }

    /**
     * Whether a fetched record is checked by its links. Only a record on the manager's own id in
     * the scheme the manager identifies the title by stands unchecked.
     */
    public static function checksAnchor(MediaKind $kind, ExternalIdScheme $own, MetadataProviderAnchor $anchor): bool
    {
        return $anchor->matchKind !== MetadataProviderMatchKind::User
            && (self::checks($kind, $own) || $anchor->source !== MetadataSource::SERVARR || $anchor->scheme !== $own);
    }

    /**
     * Whether a record is refused as another work: its links name ids the manager does not hold
     * and it does not carry the manager's name. A record on a media server's or an NFO file's id is
     * refused when its links contradict the manager, and a converted record when any link differs,
     * because the link it was converted from always agrees. A record on an NFO file's id is refused too
     * when its links contradict the file's other ids, because a file that names two works is sure of
     * neither. A converted TheTVDB movie record a year off the manager's still carries its year. The
     * manager's own id is never refused.
     *
     * @param array<string, string> $links The record's ids by scheme.
     */
    public static function refuses(MetadataProviderTitleSources $sources, ExternalIdScheme $own, MetadataProviderAnchor $anchor, array $links, string $title, string $originalTitle, ?int $year): bool
    {
        $witnesses = self::against($sources, $own, $anchor);
        $disputed = match (true) {
            $anchor->matchKind === MetadataProviderMatchKind::ConvertedId => self::disputes($links, $witnesses),
            $anchor->matchKind === MetadataProviderMatchKind::SourceId    => ($anchor->source === MetadataProviderAnchor::NFO_SOURCE || MediaServerService::tryFrom((string) $anchor->source) !== null)
                && self::verdict($links, $witnesses) === MetadataProviderIdVerdict::Contradicted,
            default => false,
        };
        if ($anchor->source === MetadataProviderAnchor::NFO_SOURCE) {
            $disputed = $disputed || self::verdict($links, array_diff_key($sources->fileIds, [$own->value => true])) === MetadataProviderIdVerdict::Contradicted;
        }

        $slack = $anchor->matchKind === MetadataProviderMatchKind::ConvertedId && $own === ExternalIdScheme::Tvdb && $sources->kind === MediaKind::Movie ? 1 : 0;

        return $disputed && !self::namesTitle($sources, $title, $originalTitle, $year, $slack);
    }

    /**
     * Whether a record carries the media manager's name, by its title or its original title, and
     * the manager's year, or a year at most `$yearSlack` off it. A record with no year, or a
     * manager with none, is judged by the name.
     */
    public static function namesTitle(MetadataProviderTitleSources $sources, string $title, string $originalTitle, ?int $year, int $yearSlack = 0): bool
    {
        $name = TitleSimilarity::key($sources->managerTitle);
        if ($name === '' || ($year !== null && $sources->managerYear !== null && abs($year - $sources->managerYear) > $yearSlack)) {
            return false;
        }

        return TitleSimilarity::key($title) === $name || TitleSimilarity::key($originalTitle) === $name;
    }

    /**
     * Whether any link names another id than its witness. A link must equal its witness, so an
     * id cut by its last digit, as TheTVDB stores some IMDb ids, is another id.
     *
     * @param array<string, string> $links
     * @param array<string, string> $witnesses
     */
    public static function disputes(array $links, array $witnesses): bool
    {
        foreach ($witnesses as $scheme => $id) {
            $link = $links[$scheme] ?? '';
            if ($link !== '' && strcasecmp($link, $id) !== 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a record's links say against the witnesses. One agreeing id confirms the record, so a
     * provider's stale link in one scheme does not refute it when another agrees.
     *
     * @param array<string, string> $links The record's ids by scheme.
     * @param array<string, string> $witnesses
     */
    public static function verdict(array $links, array $witnesses): MetadataProviderIdVerdict
    {
        if ($witnesses === []) {
            return MetadataProviderIdVerdict::Unwitnessed;
        }
        $differs = false;
        foreach ($witnesses as $scheme => $id) {
            $link = $links[$scheme] ?? '';
            if ($link === '') {
                continue;
            }
            if (strcasecmp($link, $id) === 0) {
                return MetadataProviderIdVerdict::Confirmed;
            }
            $differs = true;
        }

        return $differs ? MetadataProviderIdVerdict::Contradicted : MetadataProviderIdVerdict::Silent;
    }
}
