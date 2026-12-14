<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\Json;
use App\MediaTable\Fields\FieldValueNames;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MetadataProvider\Details\LinkSite;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderDetailFields;

/**
 * What the detail panel's Sources tab shows of a metadata provider beyond the match and the
 * title's names: the facts the provider keeps for the media table, such as its networks, vote
 * count, and next episode, and the Details a connection keeps on Detailed, such as keywords and
 * releases. See docs/METADATA_PROVIDERS.md "Facts kept for the media table" and "Detailed rows".
 *
 * Each fact takes the name its column has in the media table and shows its value as a cell does,
 * a code by its name, a count with its separators, and a flag as Yes or No. A fact the provider
 * never answers is left out, as its group in the builders leaves it out, and so is one the title
 * holds nothing in. A web address is a link only when it is one, so an account name a provider
 * gave in another form is shown nowhere rather than as a broken link. A trailer with an http or
 * https address is a link named by the trailer's name, and one with any other address stays text in
 * the same list.
 */
final class ProviderSourceFacts
{
    /** The facts, in the order the title group lists them, that the panel shows with the provider's other rows. */
    private const array ROW_FACTS = [
        'vote_count', 'season_count', 'series_kind', 'in_production', 'last_air_date', 'next_air_date', 'next_episode',
        'adult', 'softcore', 'budget', 'box_office', 'box_office_us', 'video', 'default_order_kind', 'order_randomized', 'airs_time',
    ];

    /** The facts that name the title somewhere else, which the panel shows with the provider's IDs. */
    private const array ID_FACTS = ['wikidata_id', 'eidr_id', 'collection_id', 'slug'];

    /** The facts that hold a list, which the panel shows as badges, as it shows the genres. */
    private const array LIST_FACTS = ['networks', 'production_countries', 'airs_days'];

    private function __construct() {}

    /**
     * The panel's parts for one provider row: `facts` and `fact_ids` as rows of a label and a
     * value, `fact_lists` and `detail_lists` as lists of a label and values, and `links` and
     * `trailers` as a label and a web address, where a trailer with no web address has an empty one.
     *
     * @param array<string, mixed> $row the provider's `metadataprovider_titles` row
     * @param array<string, list<string>> $detailItems the row's Details by field, see
     *        {@see \App\Web\Repositories\MediaDetailRepository::fetchMetadataProviderDetailItems()}
     * @return array{facts: list<array{label: string, value: string}>, fact_ids: list<array{label: string, value: string}>, fact_lists: list<array{label: string, values: list<string>}>, detail_lists: list<array{label: string, values: list<string>}>, links: list<array{label: string, url: string}>, trailers: list<array{label: string, url: string}>}
     */
    public static function of(string $type, array $row, array $detailItems): array
    {
        $group = MetadataProviderColumnGroups::groupKey($type, 'title');
        $given = MetadataProviderColumnGroups::columnsOf($type, 'title');
        $value = static fn(string $field): mixed => $row[MediaColumnReferenceCatalog::physicalColumn($group, $field)] ?? null;

        $facts = [];
        foreach (self::ROW_FACTS as $field) {
            $shown = $field === 'next_episode'
                ? (in_array('next_episode_number', $given, true) ? self::nextEpisode($value('next_season_number'), $value('next_episode_number')) : '')
                : (in_array($field, $given, true) ? self::shown($group, $field, $value($field)) : '');
            if ($shown !== '') {
                $facts[] = ['label' => $field === 'next_episode' ? 'Next Episode' : self::label($group, $field), 'value' => $shown];
            }
        }
        $ids = [];
        foreach (self::ID_FACTS as $field) {
            $shown = in_array($field, $given, true) ? trim(Cast::toString($value($field))) : '';
            if ($shown !== '') {
                $ids[] = ['label' => self::label($group, $field), 'value' => $shown];
            }
        }
        $lists = [];
        foreach (self::LIST_FACTS as $field) {
            $values = in_array($field, $given, true) ? self::names($value($field)) : [];
            if ($values !== []) {
                $lists[] = ['label' => self::label($group, $field), 'values' => $values];
            }
        }

        $links = [];
        $homepage = in_array('homepage', $given, true) ? LinkSite::OfficialSite->link(Cast::toString($value('homepage'))) : '';
        if ($homepage !== '') {
            $links[] = ['label' => self::label($group, 'homepage'), 'url' => $homepage];
        }
        $details = [];
        $trailers = [];
        foreach ($detailItems as $field => $items) {
            if ($field === 'trailers') {
                $trailers = self::trailers($items);
                continue;
            }
            $site = LinkSite::tryFrom($field);
            if ($site === null) {
                $details[] = ['label' => MetadataProviderDetailFields::label($field), 'values' => array_values($items)];
                continue;
            }
            foreach ($items as $item) {
                $url = $site->link($item);
                if ($url !== '') {
                    $links[] = ['label' => $site->label(), 'url' => $url];
                }
            }
        }

        return ['facts' => $facts, 'fact_ids' => $ids, 'fact_lists' => $lists, 'detail_lists' => $details, 'links' => $links, 'trailers' => $trailers];
    }

    /**
     * The trailers as links, and as text with an empty address when they have no web address. A
     * trailer is kept as "name (language): address", see {@see MetadataProviderDetailFields}, and a
     * name may hold ": " itself, so the address is what follows the last ": " when it is an http or
     * https address with no space in it.
     *
     * @param array<array-key, string> $items
     * @return list<array{label: string, url: string}>
     */
    private static function trailers(array $items): array
    {
        $trailers = [];
        foreach ($items as $item) {
            if (preg_match('~^(.*): (https?://[^\s"<>]+)$~is', $item, $parts) === 1 && LinkSite::OfficialSite->link($parts[2]) !== '') {
                $trailers[] = ['label' => trim($parts[1]) !== '' ? trim($parts[1]) : 'Trailer', 'url' => $parts[2]];
            } elseif (trim($item) !== '') {
                $trailers[] = ['label' => $item, 'url' => ''];
            }
        }

        return $trailers;
    }

    /** The name a field has in the media table, such as "Vote Count". */
    private static function label(string $group, string $field): string
    {
        return Cast::toString(MediaTableMetadata::filterFields()[$group . '.' . $field]['label'] ?? $field);
    }

    /** A value as its cell shows it: a flag as Yes or No, a count with separators, a code by its name. '' for none. */
    private static function shown(string $group, string $field, mixed $value): string
    {
        $text = trim(Cast::toString($value));
        if ($text === '') {
            return '';
        }

        return match (Cast::toString(MediaTableMetadata::filterFields()[$group . '.' . $field]['type'] ?? '')) {
            'boolean' => Cast::toInt($value) === 1 ? 'Yes' : 'No',
            'integer' => is_numeric($text) ? CountFormatter::format(Cast::toInt($value)) : $text,
            default => FieldValueNames::nameOf($group . '.' . $field, $text),
        };
    }

    /** The next episode as S05E02, or '' when the provider names none. */
    private static function nextEpisode(mixed $season, mixed $episode): string
    {
        return is_numeric($season) && is_numeric($episode) ? EpisodeCode::episode(Cast::toInt($season), Cast::toInt($episode)) : '';
    }

    /** @return list<string> The names of a stored JSON list, without the empty ones. */
    private static function names(mixed $json): array
    {
        return array_values(array_filter(
            array_map(static fn(mixed $name): string => trim(Cast::toString($name)), Json::decodeArrayOrEmpty(Cast::toString($json))),
            static fn(string $name): bool => $name !== '',
        ));
    }
}
