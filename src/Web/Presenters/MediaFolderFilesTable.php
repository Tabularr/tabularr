<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Library\Extensions\FileTypeService;
use App\Web\Repositories\MediaFolderFile;

/**
 * A folder's Files pane: one row per file on disk under the folder, of any type, and the
 * columns a person chose of what each file is as a file rather than what it holds.
 *
 * Episodes and Tracklist compare the media, and this lists the folder: a video, its
 * subtitles, the artwork and a text file beside it are each a row. When the files sit in more
 * than one of the folder's own subfolders, the pane shows one at a time, the files directly in
 * the folder first as This Folder, and the Folder column names where a file sits under the one
 * shown. The kinds filter the rows, as the kinds of Tracks do.
 *
 * Two columns mark a value unlike most, as a comparison does: an extension among the files of
 * its kind, so one MP4 among MKV videos stands out, and a video's subtitle files among the
 * videos, so an episode without the subtitle the others have stands out.
 *
 * @phpstan-type FolderFileCell array{value: string, odd: bool, usual: string}
 * @phpstan-type FolderFileRow array{id: int, name: string, path: string, kind: string, cells: array<string, FolderFileCell>}
 * @phpstan-type FolderFileColumn array{key: string, label: string, numeric: bool, width: string}
 */
final readonly class MediaFolderFilesTable
{
    /** The column family's name, for its Columns menu. */
    public const string FAMILY = 'folder_files';

    /** The setting that holds the chosen columns, apart from the comparisons' own. */
    public const string SETTING = 'ui.media_panel_folder_files_columns';

    /** A column as wide as its longest value on one line. */
    public const string WIDTH_VALUE = 'value';

    /** A column as wide as its values up to a cap, past which a value is cut. */
    public const string WIDTH_CAPPED = 'capped';

    /** A column that shares what the others leave with the name, cut in the middle. */
    public const string WIDTH_SHARED = 'shared';

    /** The key of the files directly in the folder, beside its subfolders' names. */
    public const string HERE = '.';

    /**
     * Every column the pane can show, in order. `compared` names the rows a value is set
     * against: `kind` the files of the row's kind, and `video` the videos. The setting's default
     * leaves the date added, the format's name, the exact byte count and the full path off, for
     * a person who needs them to check them in the Columns menu.
     *
     * `width` says how wide a column is. A `value` column is as wide as its longest value on one
     * line. A video's subtitle files are a `capped` column, as wide as its values up to a cap past
     * which a value is cut with the whole of it in its tooltip, because one video can carry many.
     * The full path is a `shared` column, which takes a third of the room the others leave, beside
     * the name's two thirds, and is cut in the middle like the name.
     */
    public const array COLUMNS = [
        'folder' => ['label' => 'Folder', 'compared' => '', 'numeric' => false, 'width' => self::WIDTH_VALUE],
        'type' => ['label' => 'Type', 'compared' => '', 'numeric' => false, 'width' => self::WIDTH_VALUE],
        'extension' => ['label' => 'Extension', 'compared' => 'kind', 'numeric' => false, 'width' => self::WIDTH_VALUE],
        'subtitle_files' => ['label' => 'Subtitle Files', 'compared' => 'video', 'numeric' => false, 'width' => self::WIDTH_CAPPED],
        'size' => ['label' => 'Size', 'compared' => '', 'numeric' => true, 'width' => self::WIDTH_VALUE],
        'modified' => ['label' => 'Modified', 'compared' => '', 'numeric' => false, 'width' => self::WIDTH_VALUE],
        'added' => ['label' => 'Added', 'compared' => '', 'numeric' => false, 'width' => self::WIDTH_VALUE],
        'format' => ['label' => 'Format', 'compared' => '', 'numeric' => false, 'width' => self::WIDTH_VALUE],
        'bytes' => ['label' => 'Size in Bytes', 'compared' => '', 'numeric' => true, 'width' => self::WIDTH_VALUE],
        'path' => ['label' => 'Full Path', 'compared' => '', 'numeric' => false, 'width' => self::WIDTH_SHARED],
    ];

    /**
     * The kinds a row can be, in the filter's order, with the chip's name and the Type
     * column's. A torrent, a disc image or a playlist is Other in the filter and names itself
     * in the column.
     */
    public const array KINDS = [
        FileTypeService::CATEGORY_VIDEO => ['chip' => 'Video', 'type' => 'Video'],
        FileTypeService::CATEGORY_AUDIO => ['chip' => 'Audio', 'type' => 'Audio'],
        FileTypeService::CATEGORY_SUBTITLE => ['chip' => 'Subtitles', 'type' => 'Subtitle'],
        FileTypeService::CATEGORY_IMAGE => ['chip' => 'Images', 'type' => 'Image'],
        FileTypeService::CATEGORY_TEXT => ['chip' => 'Text', 'type' => 'Text'],
        FileTypeService::CATEGORY_OTHER => ['chip' => 'Other', 'type' => 'Other'],
    ];

    /**
     * @param list<FolderFileColumn> $columns the chosen columns
     * @param list<FolderFileRow> $rows
     * @param array<string, int> $kindCounts the rows of each kind present, in the filter's order
     */
    public function __construct(
        public array $columns,
        public array $rows,
        public array $kindCounts,
    ) {}

    /**
     * The shown columns that are empty in every row, which a narrow view leaves out.
     *
     * @return list<string>
     */
    public function emptyColumns(): array
    {
        return $this->rows === [] ? [] : array_values(array_filter(
            array_column($this->columns, 'key'),
            fn(string $key): bool => !array_any($this->rows, static fn(array $row): bool => $row['cells'][$key]['value'] !== ''),
        ));
    }

    /**
     * The known columns a stored choice names, in the catalog's order.
     *
     * @return list<string>
     */
    public static function chosenColumns(string $stored): array
    {
        $named = array_map('trim', explode(',', $stored));

        return array_values(array_filter(array_keys(self::COLUMNS), static fn(string $key): bool => in_array($key, $named, true)));
    }

    /**
     * The folder's own subfolders that hold files, the files directly in the folder first as
     * This Folder, each with its file count. Empty when the files all sit in one place, since
     * there is nothing to choose.
     *
     * @param list<MediaFolderFile> $files the files under `$folder`
     * @return list<array{key: string, label: string, count: int}>
     */
    public static function groups(array $files, string $folder): array
    {
        $counts = [];
        foreach ($files as $file) {
            $key = self::groupOf($file, $folder);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        if (count($counts) < 2) {
            return [];
        }
        // A numeric folder name, such as 2019, is an integer key.
        uksort($counts, static fn(int|string $a, int|string $b): int => ((string) $a !== self::HERE) <=> ((string) $b !== self::HERE)
            ?: strnatcasecmp((string) $a, (string) $b));

        $groups = [];
        foreach ($counts as $key => $count) {
            $key = (string) $key;
            $groups[] = ['key' => $key, 'label' => $key === self::HERE ? 'This Folder' : $key, 'count' => $count];
        }

        return $groups;
    }

    /** The subfolder of `$folder` a file sits in, or {@see self::HERE} for one directly in it. */
    public static function groupOf(MediaFolderFile $file, string $folder): string
    {
        $relative = substr($file->path, strlen(rtrim($folder, '/')) + 1);
        $slash = strpos($relative, '/');

        return $slash === false ? self::HERE : substr($relative, 0, $slash);
    }

    /**
     * The subfolder a pane opens at: the one asked for when the folder has it, or the first.
     *
     * @param list<array{key: string, label: string, count: int}> $groups
     */
    public static function openingGroup(string $requested, array $groups): string
    {
        $keys = array_column($groups, 'key');

        return in_array($requested, $keys, true) ? $requested : (string) ($keys[0] ?? '');
    }

    /** The kind a file is filtered as, one of {@see self::KINDS}. */
    public static function kindOf(MediaFolderFile $file): string
    {
        $category = FileTypeService::getCategory($file->extension);

        return isset(self::KINDS[$category]) ? $category : FileTypeService::CATEGORY_OTHER;
    }

    /**
     * @param list<MediaFolderFile> $files the files shown, under `$base`
     * @param list<string> $chosen column keys, from {@see self::chosenColumns()}
     * @param string $base the folder the Folder column names a file's place under
     */
    public static function build(array $files, array $chosen, string $base, ByteFormatter $bytes, ?DateFormatter $dates): self
    {
        $prefix = rtrim($base, '/') . '/';
        $folderOf = static function (MediaFolderFile $file) use ($prefix): string {
            $relative = str_starts_with($file->path, $prefix) ? substr($file->path, strlen($prefix)) : $file->path;
            $slash = strrpos($relative, '/');

            return $slash === false ? '' : substr($relative, 0, $slash + 1);
        };
        // The files directly in the base come first, then each subfolder's, by name.
        usort($files, static fn(MediaFolderFile $a, MediaFolderFile $b): int => ($folderOf($a) !== '') <=> ($folderOf($b) !== '')
            ?: strnatcasecmp($folderOf($a), $folderOf($b))
            ?: strnatcasecmp($a->filename, $b->filename));
        $subtitles = self::subtitlesByVideo($files);

        $kinds = array_map(self::kindOf(...), $files);
        $values = [];
        foreach ($chosen as $key) {
            foreach ($files as $index => $file) {
                $values[$key][$index] = self::value($key, $file, $kinds[$index], $folderOf($file), $subtitles[$file->id] ?? '', $bytes, $dates);
            }
        }

        $columns = [];
        $usuals = [];
        foreach ($chosen as $key) {
            $columns[] = ['key' => $key, 'label' => self::COLUMNS[$key]['label'], 'numeric' => self::COLUMNS[$key]['numeric'], 'width' => self::COLUMNS[$key]['width']];
            $compared = self::COLUMNS[$key]['compared'];
            if ($compared === '') {
                continue;
            }
            foreach (array_unique($kinds) as $kind) {
                if ($compared === 'video' && $kind !== FileTypeService::CATEGORY_VIDEO) {
                    continue;
                }
                $among = array_values(array_intersect_key($values[$key], array_filter($kinds, static fn(string $rowKind): bool => $rowKind === $kind)));
                $usual = MediaComparisonTable::usual($among);
                if ($usual !== null) {
                    $usuals[$key][$kind] = $usual;
                }
            }
        }

        $rows = [];
        foreach ($files as $index => $file) {
            $cells = [];
            foreach ($chosen as $key) {
                $value = $values[$key][$index];
                $usual = $usuals[$key][$kinds[$index]] ?? null;
                $odd = $usual !== null && $value !== $usual;
                $cells[$key] = ['value' => $value, 'odd' => $odd, 'usual' => $odd ? $usual : ''];
            }
            $rows[] = ['id' => $file->id, 'name' => $file->filename, 'path' => $file->path, 'kind' => $kinds[$index], 'cells' => $cells];
        }

        $kindCounts = [];
        foreach (array_keys(self::KINDS) as $kind) {
            $count = count(array_keys($kinds, $kind, true));
            if ($count > 0) {
                $kindCounts[$kind] = $count;
            }
        }

        return new self($columns, $rows, $kindCounts);
    }

    private static function value(string $key, MediaFolderFile $file, string $kind, string $folder, string $subtitles, ByteFormatter $bytes, ?DateFormatter $dates): string
    {
        return match ($key) {
            'folder' => $folder,
            'type' => self::typeLabel($file, $kind),
            'extension' => strtoupper($file->extension),
            'subtitle_files' => $subtitles,
            'size' => $bytes->format($file->size),
            'modified' => $file->mtime > 0 ? ($dates?->styled('date', $file->mtime) ?? '') : '',
            'added' => self::addedDate($file->added, $dates),
            'format' => $file->extension === '' ? '' : FileTypeService::getLabel($file->extension),
            'bytes' => CountFormatter::format($file->size),
            'path' => $file->path,
            default => '',
        };
    }

    /** The Type column's name: the kind's, or for an Other file its own category's, such as Torrent. */
    private static function typeLabel(MediaFolderFile $file, string $kind): string
    {
        $category = FileTypeService::getCategory($file->extension);

        return $kind === FileTypeService::CATEGORY_OTHER && $category !== FileTypeService::CATEGORY_OTHER
            ? ucfirst($category)
            : self::KINDS[$kind]['type'];
    }

    /** The day the scan first saw a file, from the UTC time the database stores. */
    private static function addedDate(string $added, ?DateFormatter $dates): string
    {
        $time = $added === '' ? false : strtotime($added . ' UTC');

        return $time === false || $dates === null ? '' : $dates->styled('date', $time);
    }

    /**
     * Each video's subtitle files, named by what follows the video's own name, such as
     * `en.srt` for `Show - S01E01.en.srt` beside `Show - S01E01.mkv`. A video with none is left
     * out.
     *
     * @param list<MediaFolderFile> $files
     * @return array<int, string>
     */
    private static function subtitlesByVideo(array $files): array
    {
        $byFolder = [];
        foreach ($files as $file) {
            if (FileTypeService::getCategory($file->extension) === FileTypeService::CATEGORY_SUBTITLE) {
                $byFolder[dirname($file->path)][] = $file->filename;
            }
        }

        $names = [];
        foreach ($files as $file) {
            if (FileTypeService::getCategory($file->extension) !== FileTypeService::CATEGORY_VIDEO) {
                continue;
            }
            $stem = pathinfo($file->filename, PATHINFO_FILENAME) . '.';
            $found = [];
            foreach ($byFolder[dirname($file->path)] ?? [] as $subtitle) {
                if (str_starts_with($subtitle, $stem)) {
                    $found[] = substr($subtitle, strlen($stem));
                }
            }
            if ($found !== []) {
                natcasesort($found);
                $names[$file->id] = implode(', ', $found);
            }
        }

        return $names;
    }
}
