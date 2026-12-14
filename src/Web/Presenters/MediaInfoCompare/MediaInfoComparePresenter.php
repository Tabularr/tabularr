<?php

declare(strict_types=1);

namespace App\Web\Presenters\MediaInfoCompare;

use App\Config\Config;
use App\Core\Utils\BitrateFormatter;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\LanguageUtils;
use App\Library\Rename\ArrMediaInfoFormatter;
use App\MediaInfo\Compare\ComparedTrack;
use App\MediaInfo\Compare\TrackKind;
use App\MediaInfo\Compare\TrackMap;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Staging\StagedOutputProbe;
use App\Web\Presenters\MediaTrackLabels;
use App\Web\Presenters\StagedChangesPresenter;

/**
 * Builds the MediaInfo compare of a Before version and the After file it became, or each part
 * of a split, which is compared with the whole original.
 *
 * A row reads as changed only when a curated field differs as the field view words it, so a
 * snapshot and the trashed copy give the same map. A split's parts are shorter by design, so
 * the bit rates and cue counts measured over a part are expected to differ.
 *
 * @phpstan-import-type FieldValues from CompareFieldCatalog
 */
final class MediaInfoComparePresenter
{
    /** Fields of the General row a split part changes by design, beside its duration and size. */
    private const array SPLIT_GENERAL = ['overall_bit_rate', 'frameCount', 'streamSize', 'dataSize', 'footerSize', 'headerSize'];

    /** Fields of a track that a split part measures over its own length. */
    private const array SPLIT_TRACK = ['bit_rate', 'element_count', 'duration', 'frameCount', 'streamSize', 'samplingCount', 'bitRateMaximum'];

    /** Fields some containers do not store, so one side without them says nothing. */
    private const array UNSTORED = ['default', 'forced', 'delay', 'hearing_impaired'];

    /** Subtitle formats whose element count is a count of text cues. */
    private const array TEXT_SUBTITLES = ['SRT', 'ASS', 'SSA', 'WebVTT', 'TX3G'];

    public function __construct(
        private readonly CompareFieldCatalog    $fields,
        private readonly StagedChangesPresenter $changes,
        private readonly LanguageUtils          $languages,
        private readonly ByteFormatter          $bytes,
        private readonly Config                 $config,
    ) {}

    /**
     * @param list<MediaInfoRecord> $after One file, or the parts of a split in order.
     * @param FileReport|null $report The report of the task that replaced the version, whose
     *        lines lead the summary as they lead the Changes panel.
     * @param CompareSource $afterSource Where the After side was read. "All fields" needs every
     *        field on both sides.
     */
    public function present(
        MediaInfoRecord $before,
        array           $after,
        CompareSource   $source,
        ?FileReport     $report = null,
        CompareSource   $afterSource = CompareSource::Stored,
    ): MediaInfoCompare {
        $friendly = $this->config->settingBool('ui.mediainfo_friendly_labels');
        $isSplit = count($after) > 1;
        $allFields = $source->hasAllFields() && $afterSource->hasAllFields();
        $parts = array_map(
            fn(MediaInfoRecord $part): CompareMap => $this->map($before, $part, $isSplit, $allFields, $friendly),
            $after,
        );

        $summary = $this->changes->summary(
            $report,
            $before,
            array_map(StagedOutputProbe::fromRecord(...), $after),
            $isSplit,
            $before->general?->fileSize,
            self::totalSize($after),
            self::tagChanges($parts[0] ?? null),
        );

        $rows = $summary['rows'];
        if ($isSplit) {
            array_unshift($rows, ['label' => 'Split into', 'removed' => [], 'added' => [], 'plain' => [], 'from' => '', 'to' => '', 'note' => CountFormatter::withNoun(count($after), 'part', 'parts')]);
        }

        return new MediaInfoCompare($rows, $summary['footnote'], MediaInfoCompareKinds::all(), $parts, $source, $afterSource);
    }

    private function map(MediaInfoRecord $before, MediaInfoRecord $after, bool $isSplit, bool $allFields, bool $friendly): CompareMap
    {
        $rows = [$this->generalRow($before->general, $after->general, $isSplit, $allFields)];
        if ($before->music !== null || $after->music !== null) {
            $rows[] = $this->tagsRow($before->music, $after->music, $allFields);
        }
        $audioFile = $before->videoTracks === [] && $after->videoTracks === [];
        foreach (TrackMap::of($before, $after) as $track) {
            $rows[] = $this->trackRow($track, $isSplit, $allFields, $friendly, $audioFile);
        }

        return new CompareMap(
            $rows,
            count($before->videoTracks) + count($before->audioTracks) + count($before->textTracks),
            count($after->videoTracks) + count($after->audioTracks) + count($after->textTracks),
        );
    }

    private function generalRow(?MediaInfoGeneral $before, ?MediaInfoGeneral $after, bool $isSplit, bool $allFields): CompareRow
    {
        $expected = $isSplit ? self::SPLIT_GENERAL : [];
        $fields = self::compared($this->fields->general($before), $this->fields->general($after), $expected);
        $extra = $allFields
            ? self::compared($this->fields->extra($before, CompareFieldCatalog::GENERAL_PROPERTIES), $this->fields->extra($after, CompareFieldCatalog::GENERAL_PROPERTIES), $expected)
            : [];

        return $this->pairedRow('General', null, null, $this->generalLine($before), $this->generalLine($after), $fields, $extra);
    }

    private function tagsRow(?MediaInfoMusic $before, ?MediaInfoMusic $after, bool $allFields): CompareRow
    {
        $fields = self::compared($this->fields->tags($before), $this->fields->tags($after), []);
        $extra = $allFields
            ? self::compared($this->fields->extra($before, CompareFieldCatalog::TAG_PROPERTIES), $this->fields->extra($after, CompareFieldCatalog::TAG_PROPERTIES), [])
            : [];

        return $this->pairedRow('Tags', null, null, self::tagsLine($before), self::tagsLine($after), $fields, $extra);
    }

    private function trackRow(ComparedTrack $track, bool $isSplit, bool $allFields, bool $friendly, bool $audioFile): CompareRow
    {
        [$section, $curated] = match ($track->kind) {
            TrackKind::Video => ['Video', CompareFieldCatalog::VIDEO_PROPERTIES],
            TrackKind::Audio => ['Audio', CompareFieldCatalog::AUDIO_PROPERTIES],
            TrackKind::Text  => ['Subtitle', CompareFieldCatalog::TEXT_PROPERTIES],
        };
        $expected = $isSplit ? self::SPLIT_TRACK : [];
        $fields = self::compared($this->trackFields($track->kind, $track->before), $this->trackFields($track->kind, $track->after), $expected);
        $extra = $allFields
            ? self::compared($this->fields->extra($track->before, $curated), $this->fields->extra($track->after, $curated), $expected)
            : [];
        $before = $track->before === null ? null : $this->trackLine($track->before, $friendly, $audioFile);
        $after = $track->after === null ? null : $this->trackLine($track->after, $friendly, $audioFile);

        if ($track->isRemoved() || $track->isAdded()) {
            $kind = $track->isRemoved() ? MediaInfoCompareKinds::REMOVED : MediaInfoCompareKinds::ADDED;

            return new CompareRow($kind, MediaInfoCompareKinds::tone($kind), $section, $track->beforeNumber, $track->afterNumber, $before, $after, [], $fields, $extra);
        }

        $changes = array_values(array_filter($fields, static fn(CompareField $field): bool => $field->counts()));
        $kind = $changes !== [] || !$track->sameIdentity
            ? MediaInfoCompareKinds::CHANGED
            : ($track->moved() ? MediaInfoCompareKinds::MOVED : MediaInfoCompareKinds::SAME);
        if ($track->moved()) {
            $changes[] = new CompareField('track', 'Track', (string) $track->beforeNumber, (string) $track->afterNumber);
        }

        return new CompareRow($kind, MediaInfoCompareKinds::tone($kind), $section, $track->beforeNumber, $track->afterNumber, $before, $after, $changes, $fields, $extra);
    }

    /**
     * A row both versions have, changed when a field that counts differs.
     *
     * @param list<CompareField> $fields
     * @param list<CompareField> $extra
     */
    private function pairedRow(string $section, ?int $beforeNumber, ?int $afterNumber, CompareLine $before, CompareLine $after, array $fields, array $extra): CompareRow
    {
        $changes = array_values(array_filter($fields, static fn(CompareField $field): bool => $field->counts()));
        $kind = $changes === [] ? MediaInfoCompareKinds::SAME : MediaInfoCompareKinds::CHANGED;

        return new CompareRow($kind, MediaInfoCompareKinds::tone($kind), $section, $beforeNumber, $afterNumber, $before, $after, $changes, $fields, $extra);
    }

    /** @return FieldValues */
    private function trackFields(TrackKind $kind, MediaInfoVideo|MediaInfoAudio|MediaInfoText|null $track): array
    {
        return match (true) {
            $track instanceof MediaInfoVideo => $this->fields->video($track),
            $track instanceof MediaInfoAudio => $this->fields->audio($track),
            $track instanceof MediaInfoText  => $this->fields->text($track),
            $kind === TrackKind::Video       => $this->fields->video(null),
            $kind === TrackKind::Audio       => $this->fields->audio(null),
            default                          => $this->fields->text(null),
        };
    }

    /**
     * Both sides' fields in the curated order, then any field only the After side lists.
     *
     * A flag or a delay that one side's container does not store, as an MP4 stores no Default
     * or Forced flag, is shown but changes nothing, since that side says nothing about it.
     *
     * @param FieldValues $before
     * @param FieldValues $after
     * @param list<string> $expected
     * @return list<CompareField>
     */
    private static function compared(array $before, array $after, array $expected): array
    {
        $fields = [];
        foreach ($before + $after as $key => $field) {
            $old = $before[$key]['value'] ?? '';
            $new = $after[$key]['value'] ?? '';
            $unstored = in_array($key, self::UNSTORED, true) && ($old === '' || $new === '');
            $fields[] = new CompareField($key, $field['label'], $old, $new, $unstored || in_array($key, $expected, true));
        }

        return $fields;
    }

    private function generalLine(?MediaInfoGeneral $general): CompareLine
    {
        $size = $general->fileSize ?? 0;

        return new CompareLine(trim((string) $general?->format), array_values(array_filter([
            $general?->duration === null ? '' : DurationFormatter::position($general->duration),
            $size > 0 ? $this->bytes->format($size) : '',
        ])));
    }

    private static function tagsLine(?MediaInfoMusic $music): CompareLine
    {
        $track = $music?->trackPosition === null ? '' : 'track ' . $music->trackPosition
            . (($music->trackPositionTotal ?? 0) > 0 ? ' of ' . $music->trackPositionTotal : '');

        return new CompareLine(
            implode(' by ', array_filter([trim((string) $music?->album), trim((string) $music?->albumPerformer)])),
            array_values(array_filter([$track, $music?->originalYear === null ? '' : (string) $music->originalYear])),
        );
    }

    /**
     * The detail panel's words for a track. A format reads as the detail panel names it when
     * friendly MediaInfo labels are on, and as MediaInfo reports it when they are off. The
     * audio of a file with no video leads with its format, as a music file's track does. A
     * line reads only the columns a snapshot keeps, so both Before sources draw it alike.
     */
    private function trackLine(MediaInfoVideo|MediaInfoAudio|MediaInfoText $track, bool $friendly, bool $audioFile): CompareLine
    {
        $flags = array_values(array_filter([$track->default === true ? 'Default' : '', $track->forced === true ? 'Forced' : '']));
        if ($track instanceof MediaInfoVideo) {
            $width = $track->width ?? 0;
            $height = $track->height ?? 0;
            $codec = $friendly ? MediaTrackLabels::videoCodec($track->format) : trim((string) $track->format);

            return new CompareLine(trim($codec . ' ' . trim((string) $track->formatProfile)), array_values(array_filter([
                $width > 0 && $height > 0 ? $width . '×' . $height : '',
                ($track->bitDepth ?? 0) > 0 ? $track->bitDepth . '-bit' : '',
                ($track->frameRate ?? 0.0) > 0 ? rtrim(rtrim(number_format((float) $track->frameRate, 3, '.', ''), '0'), '.') . ' fps' : '',
                BitrateFormatter::format($track->bitRate),
                $this->ownTitle($track->title, '', $flags),
            ])), $flags);
        }

        $language = $this->languages->displayName(trim((string) ($track->languageNormalized ?? $track->language)));
        $label = $language !== '' ? $language : 'Unknown language';
        if ($track instanceof MediaInfoAudio) {
            $format = $friendly
                ? MediaTrackLabels::audio($track->format, $track->formatProfile, $track->codecId, $track->formatAdditionalFeatures, $track->formatCommercialIfAny)
                : trim((string) $track->format);
            $format = trim($format . ' ' . ArrMediaInfoFormatter::audioChannels($track->channels, $track->channelPositions));
            if ($audioFile) {
                return new CompareLine($format, array_values(array_filter([
                    ($track->samplingRate ?? 0) > 0 ? number_format((int) $track->samplingRate / 1000, 1) . ' kHz' : '',
                    BitrateFormatter::format($track->bitRate),
                    $language,
                    $this->ownTitle($track->title, $language, $flags),
                ])), $flags);
            }

            return new CompareLine($label, array_values(array_filter([
                $format,
                BitrateFormatter::format($track->bitRate),
                $this->ownTitle($track->title, $language, $flags),
            ])), $flags);
        }

        $format = $friendly ? MediaTrackLabels::subtitle($track->format, $track->codecId) : trim((string) $track->format);
        $cues = in_array(MediaTrackLabels::subtitle($track->format, $track->codecId), self::TEXT_SUBTITLES, true) && ($track->elementCount ?? 0) > 0
            ? CountFormatter::withNoun((int) $track->elementCount, 'cue', 'cues')
            : '';

        return new CompareLine($label, array_values(array_filter([$format, $cues, $this->ownTitle($track->title, $language, $flags)])), $flags);
    }

    /**
     * A track's title when it says something the language and the flags do not already say.
     *
     * @param list<string> $flags
     */
    private function ownTitle(?string $title, string $language, array $flags): string
    {
        $title = trim((string) $title);
        foreach ([$language, ...$flags] as $said) {
            if ($said !== '' && strcasecmp($title, $said) === 0) {
                return '';
            }
        }

        return $title;
    }

    /** @param list<MediaInfoRecord> $records */
    private static function totalSize(array $records): ?int
    {
        $total = 0;
        foreach ($records as $record) {
            $size = $record->general?->fileSize;
            if ($size === null) {
                return null;
            }
            $total += $size;
        }

        return $records === [] ? null : $total;
    }

    /** @return array{changed: int, total: int}|null */
    private static function tagChanges(?CompareMap $map): ?array
    {
        foreach ($map === null ? [] : $map->rows as $row) {
            if ($row->section === 'Tags') {
                return [
                    'changed' => count(array_filter($row->fields, static fn(CompareField $field): bool => $field->changed())),
                    'total' => count($row->fields),
                ];
            }
        }

        return null;
    }
}
