<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Core\Utils\TitleYear;
use App\Web\Config\DetailPanelLink;
use App\Web\Repositories\MediaCopyRow;
use App\Web\Repositories\MediaCopyTitle;

/**
 * The answer of `POST /ui/media/copy-values`: for each row of a right-click menu, the text
 * each title and MusicBrainz row of its Copy submenu copies, and the titles behind the rows.
 *
 * A value a row lacks is empty, and the menu offers a Copy row when any row has its value. An
 * episode copies `S01E09`, a file of two episodes `S01E02-E03`, and its title the episode
 * names joined by ` / `. A track copies its name, and an album has no code to copy, since a
 * track number alone says little. A movie and a folder have neither.
 *
 * `member` words the row that copies the names: Track when every named row is a track, and
 * Episode otherwise. Only an episode has a code, so that row always says Episode.
 *
 * An album and its tracks copy MusicBrainz links rather than IDs, which are too long to read:
 * the release, release group and artist of the album, and a track's own page.
 *
 * `matches` is true for a movie or a series, whose metadata provider matches the Edit submenu's
 * Metadata Matches row opens.
 */
final class MediaCopyValues
{
    /** The values each row carries, in the order the submenu lists them. */
    public const array VALUE_KEYS = [
        'title', 'title_year', 'title_code', 'entry_title',
        'musicbrainz_release_link', 'musicbrainz_release_group_link', 'musicbrainz_artist_link', 'musicbrainz_track_link',
    ];

    /**
     * @param list<MediaCopyRow> $rows
     * @param array<int, MediaCopyTitle> $titles
     * @param array<int, list<array{connection_id: int, name: string, type: string}>> $editConnections by title id
     * @param list<int> $withOrders The titles a media server holds as series, whose order it can be set to.
     * @param array<int, EpisodeMatchingPlace> $places Where the card of the one series of a menu stands on Episode Matching, by title id, which the menu opens in place of setting that series' order.
     * @return array{
     *     rows: list<array{key: string, title_id: int, values: array<string, string>}>,
     *     titles: list<array{id: int, name: string, path: string, edit_connections: list<array{connection_id: int, name: string, type: string}>, episode_orders: bool, episode_matching?: array{url: string, tooltip: string}|array{why: string}, matches: bool}>,
     *     member: string
     * }
     */
    public static function payload(array $rows, array $titles, array $editConnections = [], array $withOrders = [], array $places = []): array
    {
        $list = [];
        $seen = [];
        $members = [];
        foreach ($rows as $row) {
            $title = $titles[$row->titleId] ?? null;
            if ($title === null) {
                continue;
            }
            $values = self::values($row, $title);
            if ($values['entry_title'] !== '') {
                $members[MediaKind::fromTitleKind($title->kind)?->memberTerm() ?? 'Episode'] = true;
            }
            $list[] = ['key' => $row->key, 'title_id' => $title->id, 'values' => $values];
            $seen[$title->id] = $title;
        }

        return [
            'rows' => $list,
            'titles' => array_values(array_map(static fn(MediaCopyTitle $title): array => [
                'id' => $title->id,
                'name' => $title->title,
                'path' => $title->path,
                'edit_connections' => $editConnections[$title->id] ?? [],
                'episode_orders' => in_array($title->id, $withOrders, true),
                ...(isset($places[$title->id]) ? ['episode_matching' => $places[$title->id]->toArray()] : []),
                'matches' => in_array(MediaKind::fromTitleKind($title->kind), [MediaKind::Movie, MediaKind::Series], true),
            ], $seen)),
            'member' => count($members) === 1 ? (string) array_key_first($members) : 'Episode',
        ];
    }

    /** @return array<string, string> */
    private static function values(MediaCopyRow $row, MediaCopyTitle $title): array
    {
        $kind = MediaKind::fromTitleKind($title->kind);
        $code = $kind === MediaKind::Series ? self::episodeCode($row->entries) : '';
        $names = $kind === MediaKind::Movie ? [] : array_values(array_unique(array_filter(
            array_map(static fn(array $entry): string => $entry['name'], $row->entries),
            static fn(string $name): bool => $name !== '',
        )));

        return [
            'title' => $title->title,
            'title_year' => $title->title !== '' && $title->year > 0 ? TitleYear::name($title->title, $title->year) : '',
            'title_code' => $title->title !== '' && $code !== '' ? $title->title . ' ' . $code : '',
            'entry_title' => implode(' / ', $names),
            'musicbrainz_release_link' => DetailPanelLink::musicBrainzUrl('release', $title->musicBrainzReleaseId),
            'musicbrainz_release_group_link' => DetailPanelLink::musicBrainzUrl('release_group', $title->musicBrainzReleaseGroupId),
            'musicbrainz_artist_link' => DetailPanelLink::musicBrainzUrl('artist', $title->musicBrainzArtistId),
            'musicbrainz_track_link' => implode("\n", array_map(
                static fn(string $id): string => DetailPanelLink::musicBrainzUrl('track', $id),
                array_values(array_unique($row->musicBrainzTrackIds)),
            )),
        ];
    }

    /**
     * `S01E09`, or `S01E02-E03` for a file of two episodes, from its first volume. A file
     * outside every volume has no code.
     *
     * @param list<array{volume: int|null, number: int, name: string}> $entries
     */
    private static function episodeCode(array $entries): string
    {
        if ($entries === [] || $entries[0]['volume'] === null) {
            return '';
        }
        $first = $entries[0]['number'];
        $last = $entries[count($entries) - 1]['number'];

        return sprintf('S%02dE%02d', $entries[0]['volume'], $first) . ($last !== $first ? sprintf('-E%02d', $last) : '');
    }
}
