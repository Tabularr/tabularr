<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\FileExtension;
use App\Core\Files\FileTypeService;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\MediaInfo\Compare\TrackIdentity;
use App\MediaInfo\Compare\TrackPairing;
use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaProcessing\Splitting\ExactCutSentence;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputProbe;
use App\Tasks\Staging\StagedProbeTrack;

/**
 * What the Changes panel lists for a staged row: only what differs from the original.
 *
 * It draws on the report the task wrote and on each output's probe, compared with the
 * original's stored MediaInfo. A split's parts are each shorter than the original by
 * design, so their durations are left out and their tracks are compared one part at a time.
 * Tracks pair as the MediaInfo compare's track map pairs them, so a re-encoded track reads
 * as one changed row in both. Anything equal on both sides is left out, and the closing line
 * says so. A subtitle file that goes to the trash whole, such as the VobSub pair of a split
 * that no part gets, is a removed line after the report's rows.
 *
 * @phpstan-type ChangeRow array{label: string, removed: list<string>, added: list<string>, plain: list<string>, from: string, to: string, note: string}
 * @phpstan-type TrackDiff array{removed: array<string, string>, added: array<string, string>, changed: array<string, array{raw: string, from: string, to: string}>}
 */
final class StagedChangesPresenter
{
    public function __construct(
        private readonly LanguageUtils $languages,
        private readonly ByteFormatter $bytes,
        private readonly Config $config,
        private readonly UnreachableRootGuard $rootGuard,
    ) {}

    /**
     * @return array{
     *     rows: list<ChangeRow>,
     *     footnote: string,
     *     subtitle: array{original: string, output: string}|null,
     * }
     */
    public function present(StagedOutput $row, ?MediaInfoRecord $original): array
    {
        $probes = [];
        $parts = 0;
        foreach ($row->files as $file) {
            if ($file->role === StagedFileRole::Part) {
                $parts++;
            }
            if ($file->role->holdsTemp() && $file->probe !== null) {
                $probes[] = $file->probe;
            }
        }

        $summary = $this->summary($row->report, $original, $probes, $parts > 1, $row->replacedBytes(), $row->bytes, trashedWhole: self::subtitlesTrashedWhole($row), embedded: $row->replaces());

        $subtitle = $this->subtitleTexts($row);

        return [
            'rows' => $summary['rows'],
            'footnote' => $subtitle !== null ? 'The diff above shows what the task changed in the subtitle.' : $summary['footnote'],
            'subtitle' => $subtitle,
        ];
    }

    /**
     * The text of the row's original and of the output that waits to be written in its place,
     * which the Changes panel and the compare dialog both draw as a diff, or null when the row
     * has no such output or either text cannot be read. Both are asked from a child on a share,
     * so a silent one leaves the diff out.
     *
     * @return array{original: string, output: string}|null
     */
    public function subtitleTexts(StagedOutput $row): ?array
    {
        $file = self::inPlaceFile($row);
        if ($file === null) {
            return null;
        }
        $originalText = $this->rootGuard->read($row->sourcePath, SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES);
        $outputText = $this->rootGuard->read($file->tempPath, SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES);

        return is_string($originalText) && is_string($outputText) ? ['original' => $originalText, 'output' => $outputText] : null;
    }

    /** Whether the row waits to write a subtitle file in its original's place, whose diff the compare dialog shows. */
    public static function waitsAsASubtitleFile(StagedOutput $row): bool
    {
        $file = self::inPlaceFile($row);

        return $file !== null && CueListLoader::canRead(FileExtension::of($file->finalPath !== '' ? $file->finalPath : $row->sourcePath));
    }

    /** The row's output that is written in its original's place, the first where a row holds more. */
    public static function inPlaceFile(StagedOutput $row): ?StagedFile
    {
        foreach ($row->files as $file) {
            if ($file->role === StagedFileRole::InPlace) {
                return $file;
            }
        }

        return null;
    }

    /**
     * The rows that say how outputs differ from their original, and the closing line. The
     * Changes panel and the summary of a MediaInfo compare both draw them, so the two agree.
     *
     * A null size leaves the Size row out. `$tags` counts the curated music tags that changed,
     * which only a compare knows, since a staged probe keeps no tags. `$trashedWhole` names the
     * subtitle files that go to the trash whole, which follow the report's rows as removed lines, and
     * `$embedded` says that the new version holds them, as Embed Subtitles leaves them.
     *
     * @param list<StagedOutputProbe> $outputs
     * @param array{changed: int, total: int}|null $tags
     * @param list<string> $trashedWhole
     * @return array{rows: list<ChangeRow>, footnote: string}
     */
    public function summary(
        ?FileReport      $report,
        ?MediaInfoRecord $original,
        array            $outputs,
        bool             $isSplit,
        ?int             $sourceBytes,
        ?int             $outputBytes,
        ?array           $tags = null,
        array            $trashedWhole = [],
        bool             $embedded = false,
    ): array {
        $rows = [];
        foreach ($report === null ? [] : $report->details as $detail) {
            if ($detail->kind === FileReportDetail::TAGS && $detail->items !== []) {
                $texts = array_column($detail->items, 'text');
                $label = $detail->label !== '' ? $detail->label : 'Task';
                $rows[] = match ($detail->tone) {
                    FileReportTagTone::Removed => self::line($label, removed: $texts),
                    FileReportTagTone::Added   => self::line($label, added: $texts),
                    default                    => self::line($label, plain: $texts),
                };
            }
        }
        if ($trashedWhole !== []) {
            $rows[] = self::line('Subtitles moved to the trash', removed: $trashedWhole, note: match (true) {
                $embedded => count($trashedWhole) === 1 ? 'The new version holds it as a track.' : 'The new version holds them as tracks.',
                count($trashedWhole) === 1 => 'No part gets it.',
                default => 'No part gets them.',
            });
        }

        $before = $original !== null ? StagedOutputProbe::fromRecord($original) : null;
        $unchanged = [];
        if ($before !== null && $outputs !== []) {
            $rows = [...$rows, ...$this->compare(
                $before,
                $outputs,
                $isSplit,
                $this->config->settingBool('ui.mediainfo_friendly_labels'),
                $unchanged,
            )];
            // The video of a file Exact Cuts cut keeps its format while seconds of it were re-encoded, as the row says.
            if ($report !== null && self::wasCutExactly($report)) {
                $unchanged = array_values(array_diff($unchanged, ['Video']));
            }
        }

        if ($tags !== null && $tags['changed'] > 0) {
            $rows[] = self::line('Tags changed', note: $tags['changed'] . ' of ' . $tags['total']);
        }

        if ($sourceBytes !== null && $outputBytes !== null) {
            $rows[] = self::line(
                'Size',
                from: $this->bytes->format($sourceBytes),
                to: $this->bytes->format($outputBytes),
                note: StagedFilesPresenter::percent($outputBytes, $sourceBytes) . ', ' . StagedFilesPresenter::signed($this->bytes, $outputBytes - $sourceBytes),
            );
        }

        return [
            'rows' => $rows,
            'footnote' => $this->footnote($before !== null && $outputs !== [], $unchanged),
        ];
    }

    private static function wasCutExactly(FileReport $report): bool
    {
        return array_any([$report->summary, ...array_column($report->details, 'text')], ExactCutSentence::isIn(...));
    }

    /**
     * The names of the subtitle files the row sends to the trash whole: each one the original
     * gives up that no subtitle of a part was cut from, in the order the row holds them.
     *
     * @return list<string>
     */
    public static function subtitlesTrashedWhole(StagedOutput $row): array
    {
        $cutFrom = [];
        foreach ($row->files as $file) {
            if ($file->role === StagedFileRole::PartSidecar && $file->fromPath !== null) {
                $cutFrom[PathNormalizer::onDiskKey($file->fromPath)] = true;
            }
        }
        $names = [];
        foreach ($row->files as $file) {
            if ($file->role !== StagedFileRole::Archive || $file->kind !== OutputKind::TrashConsumed || isset($cutFrom[PathNormalizer::onDiskKey($file->tempPath)])) {
                continue;
            }
            $name = basename($file->tempPath);
            if (FileTypeService::getCategory(strtolower(FileExtension::of($name))) === FileTypeService::CATEGORY_SUBTITLE) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @param list<StagedOutputProbe> $outputs
     * @param list<string> $unchanged Filled with what was compared and found equal.
     * @return list<ChangeRow>
     */
    private function compare(StagedOutputProbe $before, array $outputs, bool $isSplit, bool $friendlyLabels, array &$unchanged): array
    {
        $rows = [];
        $videoSame = true;
        $audio = ['removed' => [], 'added' => [], 'changed' => []];
        $subtitles = ['removed' => [], 'added' => [], 'changed' => []];
        foreach ($outputs as $after) {
            if ($before->container !== null && $after->container !== null && $before->container !== $after->container) {
                $rows['container'] = self::line('Container', from: $before->container, to: $after->container);
            }
            if (!$isSplit && $before->durationSeconds !== null && $after->durationSeconds !== null
                && abs($before->durationSeconds - $after->durationSeconds) > 1.0) {
                $rows['duration'] = self::line(
                    'Length',
                    from: DurationFormatter::position($before->durationSeconds),
                    to: DurationFormatter::position($after->durationSeconds),
                );
            }

            $videoRow = $this->videoRow($before->video, $after->video, $friendlyLabels);
            if ($videoRow !== null) {
                $videoSame = false;
                $rows['video'] = $videoRow;
            }

            $audio = self::merge($audio, $this->trackDiff($before->audio, $after->audio, MediaInfoDisplayLabels::KIND_AUDIO, $friendlyLabels));
            $subtitles = self::merge($subtitles, $this->trackDiff($before->subtitles, $after->subtitles, MediaInfoDisplayLabels::KIND_TEXT, $friendlyLabels));

            $defaultBefore = $this->defaultTrack($before->audio);
            $defaultAfter = $this->defaultTrack($after->audio);
            if ($defaultBefore !== '' && $defaultAfter !== '' && $defaultBefore !== $defaultAfter) {
                $rows['default-audio'] = self::line('Default audio', from: $defaultBefore, to: $defaultAfter);
            }
        }

        $rows = array_values($rows);
        foreach (['Audio' => $audio, 'Subtitles' => $subtitles] as $kind => $diff) {
            if ($diff['changed'] !== []) {
                $rows[] = self::line(
                    $kind,
                    from: implode(', ', array_column($diff['changed'], 'from')),
                    to: implode(', ', array_column($diff['changed'], 'to')),
                );
            }
            if ($diff['removed'] !== []) {
                $rows[] = self::line($kind . ' removed', removed: array_values($diff['removed']));
            }
            if ($diff['added'] !== []) {
                $rows[] = self::line($kind . ' added', added: array_values($diff['added']));
            }
        }

        if ($videoSame && $before->video !== []) {
            $unchanged[] = 'Video';
        }
        foreach (['audio' => [$before->audio, $audio], 'subtitles' => [$before->subtitles, $subtitles]] as $noun => [$tracks, $diff]) {
            $gone = [...array_keys($diff['removed']), ...array_column($diff['changed'], 'raw')];
            $kept = $this->languagesOf($tracks, $gone, $noun === 'audio' ? MediaInfoDisplayLabels::KIND_AUDIO : MediaInfoDisplayLabels::KIND_TEXT);
            if ($kept !== '') {
                $unchanged[] = 'the ' . $kept . ' ' . $noun;
            }
        }

        return $rows;
    }

    /**
     * The tracks the original has and the output lacks, the other way round, and the tracks
     * the output re-encoded, paired by {@see TrackPairing} as the track map pairs them. Raw
     * names key each track, and the display names are what the rows show.
     *
     * @param list<StagedProbeTrack> $before
     * @param list<StagedProbeTrack> $after
     * @return TrackDiff
     */
    private function trackDiff(array $before, array $after, string $kind, bool $friendlyLabels): array
    {
        $diff = ['removed' => [], 'added' => [], 'changed' => []];
        foreach (TrackPairing::pair(self::identities($before), self::identities($after)) as $pair) {
            $old = $pair->before === null ? null : $before[$pair->before];
            $new = $pair->after === null ? null : $after[$pair->after];
            if ($old !== null && $new === null) {
                $diff['removed'][$this->trackLabel($old, $kind, false)] = $this->trackLabel($old, $kind, $friendlyLabels);
            } elseif ($old === null && $new !== null) {
                $diff['added'][$this->trackLabel($new, $kind, false)] = $this->trackLabel($new, $kind, $friendlyLabels);
            } elseif ($old !== null && $new !== null && !$pair->sameIdentity) {
                // Two formats a friendly label names alike, such as UTF-8 and SubRip, read as
                // no change at all rather than as "SRT to SRT".
                $from = $this->trackLabel($old, $kind, $friendlyLabels);
                $to = $this->trackLabel($new, $kind, $friendlyLabels);
                if ($from === $to) {
                    continue;
                }
                $raw = $this->trackLabel($old, $kind, false);
                $diff['changed'][$raw . "\0" . $this->trackLabel($new, $kind, false)] = ['raw' => $raw, 'from' => $from, 'to' => $to];
            }
        }

        return $diff;
    }

    /**
     * Each track as the track map's pairing knows it, by its place among its kind.
     *
     * @param list<StagedProbeTrack> $tracks
     * @return list<TrackIdentity>
     */
    private static function identities(array $tracks): array
    {
        $identities = [];
        foreach (array_values($tracks) as $position => $track) {
            $identities[] = TrackIdentity::of($track->format, $track->language, $track->title, $track->channels, $track->forced, $position);
        }

        return $identities;
    }

    /**
     * @param TrackDiff $into
     * @param TrackDiff $diff
     * @return TrackDiff
     */
    private static function merge(array $into, array $diff): array
    {
        return [
            'removed' => array_replace($into['removed'], $diff['removed']),
            'added'   => array_replace($into['added'], $diff['added']),
            'changed' => array_replace($into['changed'], $diff['changed']),
        ];
    }

    /** A track as the panel names it: "German AC-3 5.1", "English Commentary AAC 2.0". */
    private function trackLabel(StagedProbeTrack $track, string $kind, bool $friendlyLabels): string
    {
        $channels = $track->channels === null ? '' : ($track->channels > 2 ? ($track->channels - 1) . '.1' : $track->channels . '.0');
        $format = $friendlyLabels
            ? MediaInfoDisplayLabels::label($kind, $track->format, $track->formatProfile)
            : $track->format;

        return trim(implode(' ', array_filter([
            $this->languages->displayName($track->language ?? '') ?: 'Unknown language',
            $track->title,
            $format,
            $channels,
            $track->forced ? 'forced' : null,
        ], static fn(?string $part): bool => $part !== null && $part !== '')));
    }

    /**
     * The Video row when the output's video differs from the original's, or null when it does
     * not. A changed format or size names each track, with its HDR format where that changed
     * too, and a changed HDR format alone names only the HDR formats, such as "Dolby Vision
     * profile 7" to "Dolby Vision profile 8.1". HDR formats are compared only when every output
     * track kept one, because a probe stored before the panel read them names none.
     *
     * @param list<StagedProbeTrack> $before
     * @param list<StagedProbeTrack> $after
     * @return ChangeRow|null
     */
    private function videoRow(array $before, array $after, bool $friendlyLabels): ?array
    {
        $hdrBefore = array_map(static fn(StagedProbeTrack $track): ?string => $track->hdr, $before);
        $hdrAfter = array_map(static fn(StagedProbeTrack $track): ?string => $track->hdr, $after);
        $hdrChanged = !in_array(null, $hdrBefore, true) && !in_array(null, $hdrAfter, true) && $hdrBefore !== $hdrAfter;

        if ($this->videoLabels($before, false, false) !== $this->videoLabels($after, false, false)) {
            $from = $this->videoLabels($before, $friendlyLabels, $hdrChanged);
            $to = $this->videoLabels($after, $friendlyLabels, $hdrChanged);

            return self::line('Video', from: $from !== '' ? $from : 'None', to: $to !== '' ? $to : 'None');
        }
        if ($hdrChanged) {
            return self::line('Video', from: implode(', ', $hdrBefore), to: implode(', ', $hdrAfter));
        }

        return null;
    }

    /**
     * The labels of video tracks, joined by commas.
     *
     * @param list<StagedProbeTrack> $tracks
     */
    private function videoLabels(array $tracks, bool $friendlyLabels, bool $withHdr): string
    {
        return implode(', ', array_map(fn(StagedProbeTrack $track): string => $this->videoLabel($track, $friendlyLabels, $withHdr), $tracks));
    }

    private function videoLabel(StagedProbeTrack $track, bool $friendlyLabels, bool $withHdr): string
    {
        $size = $track->width !== null && $track->height !== null ? $track->width . '×' . $track->height : '';
        $format = $friendlyLabels
            ? MediaInfoDisplayLabels::label(MediaInfoDisplayLabels::KIND_VIDEO, $track->format, $track->formatProfile)
            : $track->format;

        return trim(implode(' ', array_filter([$format ?? '', $size, $withHdr ? (string) $track->hdr : ''], static fn(string $part): bool => $part !== '')));
    }

    /**
     * The language of the default track, or of the first when none is marked, as players
     * choose.
     *
     * @param list<StagedProbeTrack> $tracks
     */
    private function defaultTrack(array $tracks): string
    {
        foreach ($tracks as $track) {
            if ($track->default) {
                return $this->languages->displayName($track->language ?? '');
            }
        }

        return $tracks === [] ? '' : $this->languages->displayName($tracks[0]->language ?? '');
    }

    /**
     * The languages of the tracks that survived, as "English" or "English and German".
     *
     * @param list<StagedProbeTrack> $tracks
     * @param list<string> $removed
     */
    private function languagesOf(array $tracks, array $removed, string $kind): string
    {
        $names = [];
        foreach ($tracks as $track) {
            if (in_array($this->trackLabel($track, $kind, false), $removed, true)) {
                continue;
            }
            $name = $this->languages->displayName($track->language ?? '');
            if ($name !== '') {
                $names[$name] = $name;
            }
        }

        return ListWords::joined(array_values($names));
    }

    /** @param list<string> $unchanged */
    private function footnote(bool $compared, array $unchanged): string
    {
        if (!$compared) {
            return 'The output was not probed, so only the report and the size are listed.';
        }
        if ($unchanged === []) {
            return 'Anything the output shares with the original is not listed.';
        }

        $sentence = ListWords::joined($unchanged);
        $singular = count($unchanged) === 1 && ($unchanged[0] === 'Video' || str_ends_with($unchanged[0], ' audio'));

        return ucfirst($sentence) . ($singular ? ' is' : ' are')
            . ' unchanged, so ' . ($singular ? 'it is' : 'they are') . ' not listed.';
    }

    /**
     * @param list<string> $removed
     * @param list<string> $added
     * @param list<string> $plain
     * @return ChangeRow
     */
    private static function line(
        string $label,
        array  $removed = [],
        array  $added = [],
        array  $plain = [],
        string $from = '',
        string $to = '',
        string $note = '',
    ): array {
        return ['label' => $label, 'removed' => $removed, 'added' => $added, 'plain' => $plain, 'from' => $from, 'to' => $to, 'note' => $note];
    }
}
