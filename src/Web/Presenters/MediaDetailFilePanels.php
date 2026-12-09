<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\BitrateFormatter;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Library\Rename\ArrMediaInfoFormatter;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;

/**
 * What the detail sheet's File and Tracks panes list about one file: its own facts, its
 * container, and a row per track.
 *
 * Built from the file's stored MediaInfo record, which may be absent for a file not yet
 * probed. A row is `['label', 'value']`, or `['label', 'event']` for an instant the view
 * formats through its request's `DateFormatter`. A row with nothing to say is left out.
 *
 * @phpstan-type PanelRow = array{label: string, value?: string, event?: string}
 * @phpstan-type TrackRow = array{label: string, value: string, flags: list<TrackFlag>}
 */
final readonly class MediaDetailFilePanels
{
    /** Subtitle file types whose element count is a count of text cues. */
    private const array TEXT_SUBTITLES = ['SRT', 'ASS', 'SSA', 'WebVTT', 'TX3G'];

    /**
     * @param list<string> $audioFormats
     * @param list<string> $subtitleFormats
     * @param list<PanelRow> $fileRows
     * @param list<PanelRow> $containerRows
     * @param list<PanelRow> $videoRows
     * @param list<TrackRow> $videoTracks every video track, where `videoRows` holds the first one's facts
     * @param list<TrackRow> $audioTracks
     * @param list<TrackRow> $subtitleTracks
     */
    public function __construct(
        public string $videoLabel,
        public array $audioFormats,
        public array $subtitleFormats,
        public array $fileRows,
        public array $containerRows,
        public array $videoRows,
        public array $videoTracks,
        public int $videoTrackCount,
        public array $audioTracks,
        public array $subtitleTracks,
    ) {}

    /**
     * Builds every row from the record and the file's own row. `$addedAt` is File Added, the
     * epoch {@see \App\Library\Statistics\LibraryAddedDates::FILE_SQL} reads, or 0.
     */
    public static function fromRecord(
        ?MediaInfoRecord $record,
        string $filename,
        int $fileSize,
        int $fileMtime,
        int $addedAt,
        ByteFormatter $bytes,
        LanguageUtils $languages,
    ): self {
        $general = $record?->general;
        $video = $record?->videoTracks[0] ?? null;
        $audio = $record === null ? [] : array_values($record->audioTracks);
        $text = $record === null ? [] : array_values($record->textTracks);

        $fileRows = self::rows([
            ['label' => 'Name', 'value' => $filename],
            ['label' => 'Size', 'value' => $fileSize > 0 ? $bytes->format($fileSize) : ''],
            ['label' => 'Bytes', 'value' => $fileSize > 0 ? number_format($fileSize) : ''],
            ['label' => 'Overall bitrate', 'value' => self::bitrate($general?->overallBitRate)],
            ['label' => 'Modified', 'event' => $fileMtime > 0 ? (string) $fileMtime : ''],
            ['label' => 'Added', 'event' => $addedAt > 0 ? (string) $addedAt : ''],
        ]);

        $containerRows = self::rows([
            ['label' => 'Format', 'value' => self::containerFormat($general?->format, $general?->formatVersion)],
            ['label' => 'Tracks', 'value' => self::trackCounts($general?->videoCount, $general?->audioCount, $general?->textCount)],
            ['label' => 'Duration', 'value' => self::exactDuration($general?->duration)],
            ['label' => 'Title', 'value' => trim((string) $general?->title)],
            ['label' => 'Muxed with', 'value' => self::application($general?->encodedApplication)],
            ['label' => 'Muxing library', 'value' => trim((string) $general?->encodedLibrary)],
            ['label' => 'Encoded', 'value' => substr(trim((string) $general?->encodedDate), 0, 10)],
        ]);

        return new self(
            videoLabel: $video === null ? '' : MediaTrackLabels::video($video->format, $video->width, $video->height, $video->frameRate),
            audioFormats: MediaTrackLabels::distinct(array_values(array_map(self::audioFormat(...), $audio))),
            subtitleFormats: MediaTrackLabels::distinct(array_values(array_map(self::subtitleFormat(...), $text))),
            fileRows: $fileRows,
            containerRows: $containerRows,
            videoRows: $video === null ? [] : self::videoRows($video),
            videoTracks: $record === null ? [] : array_values(array_filter(array_map(
                self::videoTrackRow(...),
                array_values($record->videoTracks),
            ), static fn(array $row): bool => $row['label'] !== '')),
            videoTrackCount: $record === null ? 0 : count($record->videoTracks),
            audioTracks: array_values(array_map(
                static fn(MediaInfoAudio $track, int $index): array => self::audioRow($track, $index, $languages),
                $audio,
                array_keys($audio),
            )),
            subtitleTracks: array_values(array_map(
                static fn(MediaInfoText $track, int $index): array => self::subtitleRow($track, $index, $languages),
                $text,
                array_keys($text),
            )),
        );
    }

    /** Whether there is anything beyond the file's own size and dates to show. */
    public function hasMediaInfo(): bool
    {
        return $this->containerRows !== [] || $this->videoRows !== [] || $this->audioTracks !== [] || $this->subtitleTracks !== [];
    }

    /**
     * @param list<array{label: string, value?: string, event?: string}> $rows
     * @return list<PanelRow>
     */
    private static function rows(array $rows): array
    {
        return array_values(array_filter(
            $rows,
            static fn(array $row): bool => ($row['value'] ?? $row['event'] ?? '') !== '',
        ));
    }

    /** @return list<PanelRow> */
    private static function videoRows(MediaInfoVideo $video): array
    {
        $profile = trim((string) $video->formatProfile);
        if ($profile !== '' && trim((string) $video->formatLevel) !== '') {
            $profile .= '@L' . trim((string) $video->formatLevel);
        }
        $codec = trim(MediaTrackLabels::videoCodec($video->format) . ' ' . $profile);
        if (trim((string) $video->formatTier) !== '') {
            $codec .= ', ' . trim((string) $video->formatTier) . ' tier';
        }

        $resolution = ($video->width ?? 0) > 0 && ($video->height ?? 0) > 0 ? $video->width . 'x' . $video->height : '';
        $aspect = self::aspectRatio($video->displayAspectRatio);
        if ($resolution !== '' && $aspect !== '') {
            $resolution .= ', ' . $aspect;
        }

        $frameRate = ($video->frameRate ?? 0.0) > 0 ? self::number($video->frameRate, 3) . ' fps' : '';
        $mode = match (strtoupper(trim((string) $video->frameRateMode))) {
            'CFR' => 'constant',
            'VFR' => 'variable',
            default => '',
        };
        if ($frameRate !== '' && $mode !== '') {
            $frameRate .= ', ' . $mode;
        }

        $dynamicRange = ArrMediaInfoFormatter::videoDynamicRangeType(ArrMediaInfoFormatter::hdrFormatWithCompatibility($video->hdrFormat, $video->hdrFormatCompatibility));
        $color = implode(', ', array_filter([
            trim(trim((string) $video->colorSpace) . ' ' . trim((string) $video->chromaSubsampling)),
            trim((string) $video->colourPrimaries),
            trim((string) $video->colourRange) !== '' ? strtolower(trim((string) $video->colourRange)) . ' range' : '',
        ]));

        return self::rows([
            ['label' => 'Codec', 'value' => $codec],
            ['label' => 'Resolution', 'value' => $resolution],
            ['label' => 'Frame rate', 'value' => $frameRate],
            ['label' => 'Bit depth', 'value' => ($video->bitDepth ?? 0) > 0 ? $video->bitDepth . ' bit' : ''],
            ['label' => 'Dynamic range', 'value' => $dynamicRange !== '' ? $dynamicRange : 'SDR'],
            ['label' => 'Color', 'value' => $color],
            ['label' => 'Bitrate', 'value' => self::bitrate($video->bitRate)],
            ['label' => 'Encoder', 'value' => self::encoder($video->encodedLibraryName, $video->encodedLibraryVersion)],
        ]);
    }

    /** @return TrackRow */
    private static function videoTrackRow(MediaInfoVideo $track): array
    {
        $detail = array_filter(self::videoRows($track), static fn(array $row): bool => $row['label'] !== 'Codec');

        return [
            'label' => MediaTrackLabels::video($track->format, $track->width, $track->height, $track->frameRate),
            'value' => implode(', ', array_map(static fn(array $row): string => (string) ($row['value'] ?? ''), $detail)),
            'flags' => [],
        ];
    }

    private static function audioFormat(MediaInfoAudio $track): string
    {
        return MediaTrackLabels::audio(
            $track->format,
            $track->formatProfile,
            $track->codecId,
            $track->formatAdditionalFeatures,
            $track->formatCommercialIfAny,
        );
    }

    private static function subtitleFormat(MediaInfoText $track): string
    {
        return MediaTrackLabels::subtitle($track->format, $track->codecId);
    }

    /** @return TrackRow */
    private static function audioRow(MediaInfoAudio $track, int $index, LanguageUtils $languages): array
    {
        $value = implode(', ', array_filter([
            trim(self::audioFormat($track) . ' ' . ArrMediaInfoFormatter::audioChannels($track->channels, $track->channelPositions)),
            self::bitrate($track->bitRate),
        ]));

        $flags = self::flags($track->default, $track->forced);

        return [
            'label' => self::trackLabel($index, $track->languageNormalized ?? $track->language, $track->title, $flags, $languages),
            'value' => $value,
            'flags' => $flags,
        ];
    }

    /** @return TrackRow */
    private static function subtitleRow(MediaInfoText $track, int $index, LanguageUtils $languages): array
    {
        $format = self::subtitleFormat($track);
        $cues = in_array($format, self::TEXT_SUBTITLES, true) && ($track->elementCount ?? 0) > 0
            ? CountFormatter::format((int) $track->elementCount) . ' cues'
            : '';

        $flags = self::flags($track->default, $track->forced);

        return [
            'label' => self::trackLabel($index, $track->languageNormalized ?? $track->language, $track->title, $flags, $languages),
            'value' => implode(', ', array_filter([$format, $cues])),
            'flags' => $flags,
        ];
    }

    /**
     * `#2 Tagalog`, followed by the track's own title when it says something that neither the
     * language nor a flag badge already says.
     *
     * @param list<TrackFlag> $flags
     */
    private static function trackLabel(int $index, ?string $language, ?string $title, array $flags, LanguageUtils $languages): string
    {
        $name = $languages->displayName(trim((string) $language));
        $label = '#' . ($index + 1) . ($name !== '' ? ' ' . $name : '');
        $title = trim((string) $title);
        $said = [$name, ...array_map(static fn(TrackFlag $flag): string => $flag->title(), $flags)];
        $repeats = array_filter($said, static fn(string $word): bool => strcasecmp($title, $word) === 0);
        if ($title !== '' && $repeats === []) {
            $label .= ', ' . $title;
        }

        return $label;
    }

    /**
     * The track's flag badges in the order `TrackFlag` lists them, Forced before Default, which
     * is the order players and Edit Tracks use.
     *
     * @return list<TrackFlag>
     */
    private static function flags(?bool $default, ?bool $forced): array
    {
        $flags = [];
        foreach ([[TrackFlag::Forced, $forced], [TrackFlag::Default, $default]] as [$flag, $on]) {
            if ($on === true) {
                $flags[] = $flag;
            }
        }

        return $flags;
    }

    /** `2.41 Mb/s` from a megabit up, `640 kb/s` below it, '' for no value. */
    private static function bitrate(?int $bitsPerSecond): string
    {
        return BitrateFormatter::format($bitsPerSecond);
    }

    /** `1h 2m 3s`, `31m 2s` or `45s`. */
    private static function exactDuration(?float $seconds): string
    {
        $total = (int) round((float) $seconds);
        if ($total <= 0) {
            return '';
        }
        $hours = intdiv($total, 3600);
        $minutes = intdiv($total % 3600, 60);
        $secs = $total % 60;

        return trim(($hours > 0 ? $hours . 'h ' : '') . ($hours > 0 || $minutes > 0 ? $minutes . 'm ' : '') . $secs . 's');
    }

    private static function containerFormat(?string $format, ?string $version): string
    {
        $format = trim((string) $format);
        $version = strtolower(trim((string) $version));
        if ($format === '' || $version === '') {
            return $format;
        }

        return $format . ', ' . (str_starts_with($version, 'version') ? $version : 'version ' . $version);
    }

    private static function trackCounts(?int $video, ?int $audio, ?int $text): string
    {
        $parts = [];
        foreach ([['video', 'video', $video], ['audio', 'audio', $audio], ['subtitle', 'subtitles', $text]] as [$singular, $plural, $count]) {
            if (($count ?? 0) > 0) {
                $parts[] = CountFormatter::withNoun($count, $singular, $plural);
            }
        }

        return implode(', ', $parts);
    }

    /** The muxing application without its release code name, such as `mkvmerge v97.0 64-bit`. */
    private static function application(?string $application): string
    {
        return trim((string) preg_replace('/\s*\([^)]*\)/', '', trim((string) $application)));
    }

    /** The encoder name and the version up to its first build qualifier, such as `x265 3.5`. */
    private static function encoder(?string $name, ?string $version): string
    {
        $version = (string) preg_replace('/[+:\s].*$/', '', trim((string) $version));

        return trim(trim((string) $name) . ' ' . $version);
    }

    /** The familiar name of a display aspect ratio, or the ratio to two decimals. */
    private static function aspectRatio(?float $ratio): string
    {
        $ratio = (float) $ratio;
        if ($ratio <= 0) {
            return '';
        }
        foreach (['4:3' => 4 / 3, '16:9' => 16 / 9, '1.85:1' => 1.85, '2.39:1' => 2.39] as $name => $value) {
            if (abs($ratio - $value) < 0.01) {
                return $name;
            }
        }

        return self::number($ratio, 2) . ':1';
    }

    /** A decimal without trailing zeros, such as `23.976` or `2.4`. */
    private static function number(float $value, int $decimals): string
    {
        return rtrim(rtrim(number_format($value, $decimals, '.', ''), '0'), '.');
    }
}
