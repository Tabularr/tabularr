<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\LanguageUtils;
use App\Web\Repositories\MediaComparisonFile;
use App\Web\Repositories\MediaComparisonTrack;

/**
 * What a folder's files hold between them: one row per kind of track, language, format and
 * track title, with how many files carry it and in how many it plays by default.
 *
 * A folder's Tracks pane shows it in place of one file's tracks, and the selection band's Totals
 * pane for the selected files, with a row per release group as well. The rows most files share
 * come first, and a row fewer files carry than the folder holds is marked, so a season with one
 * AVC episode among HEVC ones shows that episode's video at a glance.
 *
 * @phpstan-type TotalsRow array{kind: string, kindLabel: string, language: string, languageName: string, format: string, title: string, files: int, defaultIn: int, odd: bool}
 */
final readonly class MediaTrackTotals
{
    /** The kind of a release group's row, which names no track. */
    public const string RELEASE_GROUP = 'release_group';

    private const array KIND_ORDER = [MediaComparisonTrack::VIDEO => 0, MediaComparisonTrack::AUDIO => 1, MediaComparisonTrack::SUBTITLE => 2, self::RELEASE_GROUP => 3];
    private const array KIND_LABELS = [MediaComparisonTrack::VIDEO => 'Video', MediaComparisonTrack::AUDIO => 'Audio', MediaComparisonTrack::SUBTITLE => 'Subtitle', self::RELEASE_GROUP => 'Release group'];

    /** @param list<TotalsRow> $rows */
    public function __construct(
        public int $fileCount,
        public array $rows,
    ) {}

    /**
     * @param list<MediaComparisonFile> $files
     * @param bool $withReleaseGroups add a row per release group, with how many files it made
     */
    public static function build(array $files, LanguageUtils $languages, bool $withReleaseGroups = false): self
    {
        /** @var array<string, TotalsRow> $rows */
        $rows = [];
        foreach ($files as $file) {
            if ($withReleaseGroups && $file->releaseGroup !== '') {
                $key = self::RELEASE_GROUP . "\0" . $file->releaseGroup;
                $rows[$key] ??= [
                    'kind' => self::RELEASE_GROUP,
                    'kindLabel' => self::KIND_LABELS[self::RELEASE_GROUP],
                    'language' => '',
                    'languageName' => '',
                    'format' => $file->releaseGroup,
                    'title' => '',
                    'files' => 0,
                    'defaultIn' => 0,
                    'odd' => false,
                ];
                $rows[$key]['files']++;
            }
            $seen = [];
            foreach ($file->tracks as $track) {
                $key = implode("\0", [$track->kind, $track->language, $track->format, $track->title]);
                $rows[$key] ??= [
                    'kind' => $track->kind,
                    'kindLabel' => self::KIND_LABELS[$track->kind] ?? $track->kind,
                    'language' => $track->language,
                    'languageName' => $track->language !== '' ? $languages->displayName($track->language) : '',
                    'format' => $track->format,
                    'title' => $track->title,
                    'files' => 0,
                    'defaultIn' => 0,
                    'odd' => false,
                ];
                // A file with two identical tracks counts once, so the count stays a count of files.
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $rows[$key]['files']++;
                    if ($track->default) {
                        $rows[$key]['defaultIn']++;
                    }
                }
            }
        }

        $total = count($files);
        $list = array_values($rows);
        foreach ($list as $index => $row) {
            $list[$index]['odd'] = $row['files'] < $total;
        }
        usort($list, static fn(array $a, array $b): int => [$b['files'], self::KIND_ORDER[$a['kind']] ?? 9, $a['language'], $a['format']]
            <=> [$a['files'], self::KIND_ORDER[$b['kind']] ?? 9, $b['language'], $b['format']]);

        return new self($total, $list);
    }
}
