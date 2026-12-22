<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Core\Files\FileExtension;
use App\Core\Utils\BitrateFormatter;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\EpisodeCode;
use App\Web\Repositories\MediaComparisonFile;
use App\Web\Repositories\MediaComparisonTrack;

/**
 * A comparison table: one row per file, its episode or track, and the columns a person chose.
 *
 * The media panel's Episodes, Tracklist and a folder's Files panes draw it, and the selection
 * band's Files pane will. In a compared column a value unlike most rows is marked, and the mark
 * names the usual value. When two values tie for most rows there is no usual value, and nothing
 * is marked. Every chosen column shows, one no row has a value for as an empty column, so a
 * column checked in the Columns menu always appears. A film's extra is no version of
 * the film, so it shows its type as its release group and takes no part in the marking.
 *
 * Each table family keeps its own choice of columns in a setting of its own, apart from the
 * media table's column preset, so a quick comparison never changes the table.
 *
 * @phpstan-type ComparisonCell array{value: string, odd: bool, usual: string}
 * @phpstan-type ComparisonRow array{id: int, code: string, title: string, current: bool, cells: array<string, ComparisonCell>, release: string, releaseEdition: string}
 * @phpstan-type ComparisonColumn array{key: string, label: string, compared: bool}
 */
final readonly class MediaComparisonTable
{
    public const string EPISODES = 'episodes';
    public const string SELECTION = 'selection';

    /**
     * Every column a comparison can show, in order. A compared column marks the odd value. The
     * settings' defaults leave the audio languages, the release facts, the container and the
     * file name off, so the Columns menu has more to offer than a pane's width shows at once.
     */
    public const array COLUMNS = [
        'aired' => ['label' => 'Aired', 'compared' => false],
        'runtime' => ['label' => 'Runtime', 'compared' => false],
        'size' => ['label' => 'Size', 'compared' => false],
        'bitrate' => ['label' => 'Bitrate', 'compared' => false],
        'video' => ['label' => 'Video', 'compared' => true],
        'audio' => ['label' => 'Audio', 'compared' => true],
        'audio_languages' => ['label' => 'Audio Languages', 'compared' => true],
        'subtitles' => ['label' => 'Subtitles', 'compared' => true],
        'quality' => ['label' => 'Quality', 'compared' => true],
        'service' => ['label' => 'Service', 'compared' => true],
        'edition' => ['label' => 'Edition', 'compared' => false],
        'release_group' => ['label' => 'Release Group', 'compared' => true],
        'container' => ['label' => 'Container', 'compared' => true],
        'modified' => ['label' => 'Modified', 'compared' => false],
        'filename' => ['label' => 'Filename', 'compared' => false],
    ];

    /**
     * @param list<ComparisonColumn> $columns the chosen columns
     * @param list<ComparisonRow> $rows
     */
    public function __construct(
        public array $columns,
        public array $rows,
        public string $codeLabel,
        public bool $hasCodes,
    ) {}

    /** The setting that holds a family's choice of columns. */
    public static function settingKey(string $family): string
    {
        return $family === self::SELECTION ? 'ui.media_panel_selection_columns' : 'ui.media_panel_episode_columns';
    }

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
     * @param list<MediaComparisonFile> $files
     * @param list<string> $chosen column keys, from {@see self::chosenColumns()}
     * @param bool $withVolume code each row with its volume too, `S01E09` rather than `E09`, for
     *        a table that spans volumes
     */
    public static function build(
        array $files,
        array $chosen,
        int $currentFileId,
        ?MediaKind $kind,
        ByteFormatter $bytes,
        ?DateFormatter $dates,
        bool $withVolume = false,
    ): self {
        // Each column's values, in row order.
        $values = [];
        foreach ($chosen as $key) {
            $values[$key] = array_map(static fn(MediaComparisonFile $file): string => self::value($key, $file, $bytes, $dates), $files);
        }

        $columns = [];
        $usuals = [];
        foreach ($chosen as $key) {
            $compared = self::COLUMNS[$key]['compared'];
            $columns[] = ['key' => $key, 'label' => self::COLUMNS[$key]['label'], 'compared' => $compared];
            $comparable = array_values(array_filter($values[$key], static fn(int $index): bool => $files[$index]->extra === '', ARRAY_FILTER_USE_KEY));
            $usual = $compared ? self::usual($comparable) : null;
            if ($usual !== null) {
                $usuals[$key] = $usual;
            }
        }

        // A selection's files can span titles, and then each row names its title.
        $titleNames = array_unique(array_map(static fn(MediaComparisonFile $file): string => $file->titleName, $files));
        $namesTitles = count($titleNames) > 1;

        $rows = [];
        foreach ($files as $index => $file) {
            $cells = [];
            foreach ($chosen as $key) {
                $value = $values[$key][$index] ?? '';
                $usual = $file->extra === '' ? $usuals[$key] ?? null : null;
                $odd = $usual !== null && $value !== $usual;
                $cells[$key] = ['value' => $value, 'odd' => $odd, 'usual' => $odd ? $usual : ''];
            }
            $rows[] = [
                'id' => $file->id,
                'code' => self::code($file, MediaKind::fromTitleKind($file->titleKind) ?? $kind, $withVolume),
                'title' => $namesTitles && $file->titleName !== '' ? $file->titleName . ', ' . self::title($file) : self::title($file),
                'current' => $file->id === $currentFileId,
                'cells' => $cells,
                'release' => $file->release,
                'releaseEdition' => $file->releaseEdition,
            ];
        }

        $hasCodes = array_filter($rows, static fn(array $row): bool => $row['code'] !== '') !== [];

        return new self($columns, $rows, $kind === MediaKind::Music ? '#' : 'Ep', $hasCodes);
    }

    /**
     * The volumes the files fall in, for the segmented control over a table, with each one's
     * file count. Files outside every volume come last as Other Files.
     *
     * @param list<MediaComparisonFile> $files
     * @return list<array{volume: int|null, label: string, count: int}>
     */
    public static function volumes(array $files, ?MediaKind $kind): array
    {
        $counts = [];
        foreach ($files as $file) {
            $key = $file->volume === null ? 'none' : (string) $file->volume;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        $group = $kind?->groupTerm() ?? '';
        $volumes = [];
        foreach ($counts as $key => $count) {
            $volume = $key === 'none' ? null : (int) $key;
            $label = match (true) {
                $volume === null => 'Other Files',
                $volume === 0 && $kind === MediaKind::Series => 'Specials',
                $group !== '' => $group . ' ' . $volume,
                default => (string) $volume,
            };
            $volumes[] = ['volume' => $volume, 'label' => $label, 'count' => $count];
        }

        return $volumes;
    }

    /**
     * The volume a comparison opens on, as its control's key: the one asked for, else the shown
     * file's, else the first numbered from 1, so a title opens on Season 1 rather than on its
     * Specials. A volume no file falls in is ignored.
     *
     * @param list<MediaComparisonFile> $files
     * @param list<array{volume: int|null, label: string, count: int}> $volumes from {@see self::volumes()}
     */
    public static function openingVolume(string $requested, array $files, int $fileId, array $volumes): string
    {
        $keys = array_map(static fn(array $volume): string => $volume['volume'] === null ? 'none' : (string) $volume['volume'], $volumes);
        if (in_array($requested, $keys, true)) {
            return $requested;
        }
        foreach ($files as $file) {
            if ($file->id === $fileId) {
                return $file->volume === null ? 'none' : (string) $file->volume;
            }
        }
        foreach ($volumes as $volume) {
            if ($volume['volume'] !== null && $volume['volume'] >= 1) {
                return (string) $volume['volume'];
            }
        }

        return $keys[0] ?? '';
    }

    /** `57m`, `1h 2m` or `2h`, for a whole number of minutes. */
    public static function runtime(?float $seconds): string
    {
        return DurationFormatter::runtime($seconds);
    }

    /**
     * The default audio track, or the first, as `EN EAC3 5.1`, with `+2` for the other tracks.
     */
    public static function audioLabel(MediaComparisonFile $file): string
    {
        $audio = $file->tracksOf(MediaComparisonTrack::AUDIO);
        if ($audio === []) {
            return '';
        }
        $chosen = $audio[0];
        foreach ($audio as $track) {
            if ($track->default) {
                $chosen = $track;
                break;
            }
        }
        $label = trim($chosen->language . ' ' . $chosen->format);

        return count($audio) > 1 ? $label . ' +' . (count($audio) - 1) : $label;
    }

    /** The first video track, as `HEVC 1080p`. */
    public static function videoLabel(MediaComparisonFile $file): string
    {
        return $file->tracksOf(MediaComparisonTrack::VIDEO)[0]->format ?? '';
    }

    private static function value(string $key, MediaComparisonFile $file, ByteFormatter $bytes, ?DateFormatter $dates): string
    {
        return match ($key) {
            'aired' => preg_match('/^\d{4}-\d{2}-\d{2}/', $file->aired, $match) === 1 ? $match[0] : $file->aired,
            'runtime' => self::runtime($file->duration),
            'size' => $file->size > 0 ? $bytes->format($file->size) : '',
            'bitrate' => BitrateFormatter::format($file->bitrate),
            'video' => self::videoLabel($file),
            'audio' => self::audioLabel($file),
            'audio_languages' => self::audioLanguages($file),
            'subtitles' => self::subtitleLabel($file),
            'quality' => $file->quality,
            'service' => $file->service,
            'edition' => $file->edition,
            'release_group' => $file->extra !== '' ? $file->extra : $file->releaseGroup,
            'container' => strtoupper(FileExtension::of($file->filename)),
            'modified' => $file->mtime > 0 ? ($dates?->styled('date', $file->mtime) ?? '') : '',
            'filename' => $file->filename,
            default => '',
        };
    }

    /** Every audio track's language once, in track order, as `JA, EN`. */
    private static function audioLanguages(MediaComparisonFile $file): string
    {
        $languages = array_filter(
            array_map(static fn(MediaComparisonTrack $track): string => $track->language, $file->tracksOf(MediaComparisonTrack::AUDIO)),
            static fn(string $language): bool => $language !== '',
        );

        return implode(', ', array_unique($languages));
    }

    /**
     * The subtitle languages once each, as `EN, EN SDH`, with a track's format standing in for
     * a language it does not name.
     */
    private static function subtitleLabel(MediaComparisonFile $file): string
    {
        $labels = [];
        foreach ($file->tracksOf(MediaComparisonTrack::SUBTITLE) as $track) {
            $label = $track->language !== '' ? $track->language : $track->format;
            if (preg_match('/\bSDH\b|hearing/i', $track->title) === 1) {
                $label .= ' SDH';
            }
            if ($track->forced) {
                $label .= ' Forced';
            }
            $labels[$label] = true;
        }

        return implode(', ', array_keys($labels));
    }

    private static function code(MediaComparisonFile $file, ?MediaKind $kind, bool $withVolume): string
    {
        if ($file->entries === []) {
            return '';
        }
        if ($kind === MediaKind::Music) {
            return (string) $file->entries[0]['number'];
        }
        $episodes = array_map(static fn(array $entry): array => [$entry['volume'] ?? $file->volume, $entry['number']], $file->entries);
        // A season the whole table shares is left out, and a file of two seasons names both.
        $withVolume = $withVolume || count(array_unique(array_column($episodes, 0))) > 1;

        return EpisodeCode::ofFile($withVolume ? $episodes : array_map(static fn(array $episode): array => [null, $episode[1]], $episodes));
    }

    private static function title(MediaComparisonFile $file): string
    {
        $names = array_values(array_filter(array_map(static fn(array $entry): string => $entry['name'], $file->entries), static fn(string $name): bool => $name !== ''));

        return $names !== [] ? implode(' / ', array_unique($names)) : $file->filename;
    }

    /**
     * The value most rows hold, or null when two values tie for most or there is one row. A
     * folder's Files mark their odd values by it too.
     *
     * @param list<string> $values
     */
    public static function usual(array $values): ?string
    {
        if (count($values) < 2) {
            return null;
        }
        $counts = array_count_values($values);
        arsort($counts);
        $top = array_slice($counts, 0, 2, true);
        $keys = array_keys($top);
        if (count($top) > 1 && $top[$keys[0]] === $top[$keys[1]]) {
            return null;
        }

        return (string) $keys[0];
    }

    /** "9 files", for a count in a table caption. */
    public static function fileCount(int $count): string
    {
        return CountFormatter::withNoun($count, 'file', 'files');
    }
}
