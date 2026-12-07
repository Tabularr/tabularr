<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Library\Merge\MetadataSourceCounts;

/**
 * The detail band's Metadata line, such as "Metadata from Radarr, TMDB, and Plex": every source the
 * title's details came from, in the order `media_title_details.metadata_sources_json` stores them,
 * the source that gave the most first.
 *
 * A media manager's details are its upstream's, so Sonarr names TheTVDB, Radarr names TMDB, and Lidarr
 * names MusicBrainz. The upstream keeps its own place when it gave details of its own, and otherwise
 * follows its manager, and its tooltip says where the manager's details come from. A media server names
 * none, because which source Plex, Jellyfin, or Emby used cannot be known. Each manager's descriptor
 * names its upstream in `detailsSource`. A source whose terms ask for a direct link wherever its data
 * shows, which is TheTVDB, links to its site when the title has no page there. See
 * docs/METADATA_PROVIDERS.md "Provider artwork and credits".
 *
 * Each name is drawn as a part that never wraps inside, with "Metadata from" kept in the first
 * part, so a narrow band breaks the line only between names. The band draws the line beside its
 * tabs, and the sheet draws it again under them for while the band has no room for it there.
 */
final readonly class MetadataSourcesLine
{
    /** The tooltip of the word Metadata. */
    public const string TOOLTIP = 'The sources this title\'s details came from, in the order of how many details each one gave.';

    /**
     * Each name the line shows, in order, with the page it links to and its tooltip.
     *
     * @param array<string, int> $counts The stored counts, as {@see MetadataSourceCounts::decode()} reads them.
     * @param array<string, string> $pages The title's page in each source, by stored key, where the app knows one.
     * @return list<array{key: string, name: string, url: string, tooltip: string}>
     */
    public static function names(array $counts, array $pages): array
    {
        $upstreams = ConnectionTypeCatalog::detailsSources();
        $keys = MetadataSourceCounts::withUpstreams(array_keys($counts));
        $managerOf = [];
        foreach ($upstreams as $manager => $upstream) {
            if (isset($counts[$manager])) {
                $managerOf[$upstream] = $manager;
            }
        }

        $names = [];
        foreach ($keys as $key) {
            $name = MetadataSourceCounts::name($key);
            $sentences = [];
            if (isset($counts[$key])) {
                $sentences[] = $name . ' gave ' . $counts[$key] . ' of this title\'s details.';
            }
            if (isset($managerOf[$key])) {
                $sentences[] = MetadataSourceCounts::name($managerOf[$key]) . '\'s details come from ' . $name . '.';
            }
            $url = $pages[$key] ?? '';
            if ($url === '') {
                $url = ConnectionTypeCatalog::attributionUrl($key) ?? '';
            }
            $names[] = ['key' => $key, 'name' => $name, 'url' => $url, 'tooltip' => implode(' ', $sentences)];
        }

        return $names;
    }

    /**
     * The line's parts, the markup inside its paragraph: each name a part that never wraps inside,
     * its link or its name with its tooltip, joined by the words between, and "Metadata from" with
     * its tooltip leading the first part.
     *
     * @param list<array{key: string, name: string, url: string, tooltip: string}> $names As {@see self::names()} gives them.
     */
    public static function partsHtml(array $names): string
    {
        $html = '';
        $count = count($names);
        foreach ($names as $index => $source) {
            $joiners = self::joiners($index, $count);
            $lead = $index === 0 ? '<span class="media-detail__metadata-word" data-tooltip="' . ViewEscape::escape(self::TOOLTIP) . '">Metadata</span> from ' : '';
            $name = $source['url'] !== ''
                ? ProviderCredit::link($source['name'], $source['url'], $source['tooltip'])
                : '<span class="media-detail__metadata-name" data-tooltip="' . ViewEscape::escape($source['tooltip']) . '">' . ViewEscape::name($source['name']) . '</span>';
            $html .= '<span class="media-detail__metadata-part">' . $lead . ViewEscape::escape($joiners['before']) . $name . ViewEscape::escape($joiners['after']) . '</span> ';
        }

        return rtrim($html);
    }

    /**
     * The words that join the names into a sentence, for the name at `$index` of `$count`: what
     * goes before it, "and " before the last of two or more, and what follows it, a comma after
     * each name but the last of three or more. The first name's lead is "Metadata from", which the
     * band draws with its tooltip.
     *
     * @return array{before: string, after: string}
     */
    public static function joiners(int $index, int $count): array
    {
        $last = $count - 1;

        return [
            'before' => $index > 0 && $index === $last ? 'and ' : '',
            'after'  => $index < $last && $last > 1 ? ',' : '',
        ];
    }
}
