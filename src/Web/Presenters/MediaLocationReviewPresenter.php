<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Library\Libraries\Location\MediaLocationMovePreview;
use App\Library\Libraries\Location\MediaLocationSettingChange;
use App\Library\Libraries\Location\MediaLocationSettingChangeKind;

/**
 * The Review step of the Change Location dialog as view data: the count tiles, the setting
 * changes with each shared added mapping collapsed into one row, and the library paths named
 * by the folder they keep under the new location.
 */
final readonly class MediaLocationReviewPresenter
{
    /** The stores a tile counts, keyed `table.column`, with the tile's label. */
    private const array TILES = [
        'media_files.file_path'   => 'Files',
        'media_titles.title_path' => 'Titles',
    ];

    /** The other counted stores, in the order the line under the tiles names them. */
    private const array OTHER_STORES = [
        'library_paths.path'                        => ['library path', 'library paths'],
        'media_file_trash_entries.trashed_path'     => ['trash entry', 'trash entries'],
        'task_trash_copies.trash_path'              => ['backup copy', 'backup copies'],
        'staged_outputs.source_path'                => ['staged file', 'staged files'],
        'runtime.mediamanager_artist_folders.folder_path' => ['Lidarr artist folder', 'Lidarr artist folders'],
        'runtime.cache_mkvmerge_entries.path'       => ['cached track read', 'cached track reads'],
    ];

    /**
     * @return array{
     *     tiles: list<array{value: string, label: string}>,
     *     others: string,
     *     changes: list<array{text: string, subjects: list<string>}>,
     *     libraryPaths: list<array{name: string, title: string}>,
     * }
     */
    public static function present(MediaLocationMovePreview $preview): array
    {
        $tiles = [];
        foreach (self::TILES as $key => $label) {
            $count = $preview->rowCounts[$key] ?? 0;
            if ($count > 0) {
                $tiles[] = ['value' => CountFormatter::format($count), 'label' => $label];
            }
        }

        $otherTotal = 0;
        $others = [];
        foreach (self::OTHER_STORES as $key => [$one, $many]) {
            $count = $preview->rowCounts[$key] ?? 0;
            if ($count > 0) {
                $otherTotal += $count;
                $others[] = CountFormatter::withNoun($count, $one, $many);
            }
        }
        if ($otherTotal > 0) {
            $tiles[] = ['value' => CountFormatter::format($otherTotal), 'label' => 'Other Records'];
        }

        return [
            'tiles'        => $tiles,
            'others'       => $others === [] ? '' : 'Other records: ' . implode(', ', $others) . '.',
            'changes'      => self::changes($preview->configChanges),
            'libraryPaths' => self::libraryPaths($preview),
        ];
    }

    /**
     * One row per change, where the connections that gain the same mapping share a row that
     * names them. A mapping only one connection gains keeps its own sentence.
     *
     * @param list<MediaLocationSettingChange> $changes
     * @return list<array{text: string, subjects: list<string>}>
     */
    private static function changes(array $changes): array
    {
        /** @var array<string, list<MediaLocationSettingChange>> $added */
        $added = [];
        $rest = [];
        foreach ($changes as $change) {
            if ($change->kind === MediaLocationSettingChangeKind::MappingAdded) {
                $added[$change->remote . "\0" . $change->to][] = $change;
                continue;
            }
            $rest[] = ['text' => $change->sentence(), 'subjects' => []];
        }

        $rows = [];
        foreach ($added as $group) {
            if (count($group) === 1) {
                $rows[] = ['text' => $group[0]->sentence(), 'subjects' => []];
                continue;
            }
            $rows[] = [
                'text'     => sprintf('%d connections gain a path mapping from %s to %s.', count($group), $group[0]->remote, $group[0]->to),
                'subjects' => array_map(static fn(MediaLocationSettingChange $change): string => $change->subject, $group),
            ];
        }

        return [...$rows, ...$rest];
    }

    /**
     * Each moved library path as the folder it keeps under the new location, with both full
     * paths for its tooltip. A library path that is the location itself shows the new location.
     *
     * @return list<array{name: string, title: string}>
     */
    private static function libraryPaths(MediaLocationMovePreview $preview): array
    {
        $move = $preview->move;
        $base = rtrim($move->newPrefix, '/') . '/';
        $paths = [];
        foreach ($preview->libraryPaths as $libraryPath) {
            $moved = $move->rewrite($libraryPath) ?? $libraryPath;
            $paths[] = [
                'name'  => str_starts_with($moved, $base) ? substr($moved, strlen($base)) : $moved,
                'title' => sprintf('%s moves to %s', $libraryPath, $moved),
            ];
        }

        return $paths;
    }
}
