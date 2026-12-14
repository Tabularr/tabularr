<?php

declare(strict_types=1);

namespace App\Web\Presenters\MediaInfoCompare;

use App\Core\Utils\BitrateFormatter;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\LanguageUtils;
use App\Library\Rename\ArrMediaInfoFormatter;
use App\MediaInfo\Display\ServiceKind;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;

/**
 * The fields a compare lists for each section, worded for the field view.
 *
 * The curated fields read only the columns {@see \App\MediaInfo\History\MediaInfoSnapshotFields}
 * keeps, so a snapshot and the trashed copy give the same curated view. "All fields" lists
 * every other stored property, with a label made from its name.
 *
 * @phpstan-type FieldValues array<string, array{label: string, value: string}>
 */
final class CompareFieldCatalog
{
    /** The properties each curated section shows, which "All fields" leaves out. */
    public const array GENERAL_PROPERTIES = ['format', 'duration', 'overallBitRate', 'fileSize', 'title', 'encodedApplication'];

    public const array VIDEO_PROPERTIES = [
        'format', 'formatProfile', 'width', 'height', 'bitDepth', 'hdrFormat', 'hdrFormatCompatibility', 'frameRate',
        'bitRate', 'colourPrimaries', 'scanType', 'language', 'languageNormalized', 'title', 'default', 'forced',
    ];

    public const array AUDIO_PROPERTIES = [
        'format', 'formatCommercialIfAny', 'channels', 'channelPositions', 'channelLayout', 'samplingRate', 'bitRate',
        'language', 'languageNormalized', 'title', 'default', 'forced', 'delay',
    ];

    public const array TEXT_PROPERTIES = [
        'format', 'language', 'languageNormalized', 'title', 'default', 'forced', 'serviceKind', 'elementCount',
    ];

    public const array TAG_PROPERTIES = [
        'album', 'albumPerformer', 'performer', 'trackTitle', 'trackPosition', 'trackPositionTotal', 'partPosition',
        'partPositionTotal', 'originalYear', 'genre',
    ];

    /** Bookkeeping, identity and per-mux properties that say nothing about the content. */
    private const array NEVER_LISTED = [
        'id', 'mediaFileId', 'sourceMtime', 'sourceSize', 'mediainfoHash', 'mediainfoVersion', 'parseSpeed', 'createdAt', 'updatedAt',
        'extra', 'misc', 'uniqueId', 'trackId', 'streamOrder', 'streamKindOrder',
    ];

    /** Words a property name spells in lower case that a label writes otherwise. */
    private const array LABEL_WORDS = [
        'id' => 'ID', 'hdr' => 'HDR', 'cabac' => 'CABAC', 'sbr' => 'SBR', 'isrc' => 'ISRC', 'mime' => 'MIME',
        'musicbrainz' => 'MusicBrainz', 'acoustid' => 'AcoustID', 'gop' => 'GOP',
    ];

    /** Properties named in MediaInfo's British spelling, labeled in the app's. */
    private const array PROPERTY_LABELS = [
        'colourRange' => 'Color range',
        'colourRangeSource' => 'Color range source',
        'colourPrimariesSource' => 'Color primaries source',
        'colourDescriptionPresent' => 'Color description present',
        'colourDescriptionPresentSource' => 'Color description present source',
    ];

    public function __construct(
        private readonly LanguageUtils $languages,
        private readonly ByteFormatter $bytes,
    ) {}

    /** @return FieldValues */
    public function general(?MediaInfoGeneral $general): array
    {
        $size = $general?->fileSize;

        return [
            'format' => self::field('Container', $general?->format),
            'duration' => self::field('Duration', $general?->duration === null ? '' : DurationFormatter::position($general->duration)),
            'overall_bit_rate' => self::field('Overall bit rate', BitrateFormatter::format($general?->overallBitRate)),
            'file_size' => self::field('File size', $size === null || $size <= 0 ? '' : $this->bytes->format($size) . ' (' . CountFormatter::withNoun($size, 'byte', 'bytes') . ')'),
            'title' => self::field('Title', $general?->title),
            'encoded_application' => self::field('Writing application', self::application($general?->encodedApplication)),
        ];
    }

    /** @return FieldValues */
    public function video(?MediaInfoVideo $track): array
    {
        $width = $track->width ?? 0;
        $height = $track->height ?? 0;

        return [
            'format' => self::field('Format', $track?->format),
            'profile' => self::field('Profile', $track?->formatProfile),
            'resolution' => self::field('Resolution', $width > 0 && $height > 0 ? $width . ' × ' . $height : ''),
            'bit_depth' => self::field('Bit depth', ($track->bitDepth ?? 0) > 0 ? $track?->bitDepth . ' bits' : ''),
            'hdr_format' => self::field('HDR format', implode(', ', array_filter([trim((string) $track?->hdrFormat), trim((string) $track?->hdrFormatCompatibility)]))),
            'frame_rate' => self::field('Frame rate', ($track->frameRate ?? 0.0) > 0 ? self::number((float) $track?->frameRate, 3) . ' fps' : ''),
            'bit_rate' => self::field('Bit rate', BitrateFormatter::format($track?->bitRate)),
            'colour_primaries' => self::field('Color primaries', $track?->colourPrimaries),
            'scan_type' => self::field('Scan type', $track?->scanType),
            ...$this->labelFields($track->languageNormalized ?? $track?->language, $track?->title, $track?->default, $track?->forced),
        ];
    }

    /** @return FieldValues */
    public function audio(?MediaInfoAudio $track): array
    {
        $format = trim((string) $track?->format);
        $commercial = trim((string) $track?->formatCommercialIfAny);
        $layout = ArrMediaInfoFormatter::audioChannels($track?->channels, $track?->channelPositions);
        $rate = $track->samplingRate ?? 0;

        return [
            'format' => self::field('Format', $commercial !== '' && $commercial !== $format ? $commercial . ($format !== '' ? ' (' . $format . ')' : '') : $format),
            'channels' => self::field('Channels', ($track->channels ?? 0) > 0 ? $track?->channels . ($layout !== '' ? ' (' . $layout . ')' : '') : ''),
            'channel_layout' => self::field('Layout', $track?->channelLayout),
            'sampling_rate' => self::field('Sample rate', $rate > 0 ? number_format($rate / 1000, 1) . ' kHz' : ''),
            'bit_rate' => self::field('Bit rate', BitrateFormatter::format($track?->bitRate)),
            ...$this->labelFields($track->languageNormalized ?? $track?->language, $track?->title, $track?->default, $track?->forced),
            'delay' => self::field('Delay', $track?->delay === null ? '' : self::milliseconds($track->delay)),
        ];
    }

    /** @return FieldValues */
    public function text(?MediaInfoText $track): array
    {
        $serviceKind = $track?->serviceKind;

        return [
            'format' => self::field('Format', $track?->format),
            ...$this->labelFields($track->languageNormalized ?? $track?->language, $track?->title, $track?->default, $track?->forced),
            'hearing_impaired' => self::field('Hearing Impaired (SDH)', $serviceKind === null ? '' : (ServiceKind::contains($serviceKind, 'HI') ? 'Yes' : 'No')),
            'element_count' => self::field('Cues', $track?->elementCount === null ? '' : CountFormatter::format($track->elementCount)),
        ];
    }

    /** @return FieldValues */
    public function tags(?MediaInfoMusic $music): array
    {
        return [
            'album' => self::field('Album', $music?->album),
            'album_artist' => self::field('Album artist', $music?->albumPerformer),
            'artist' => self::field('Artist', $music?->performer),
            'title' => self::field('Title', $music?->trackTitle),
            'track' => self::field('Track', self::position($music?->trackPosition, $music?->trackPositionTotal)),
            'disc' => self::field('Disc', self::position($music?->partPosition, $music?->partPositionTotal)),
            'year' => self::field('Year', $music?->originalYear === null ? '' : (string) $music->originalYear),
            'genre' => self::field('Genre', $music?->genre),
        ];
    }

    /**
     * Every stored property the curated section leaves out, keyed by property name.
     *
     * @param list<string> $curated
     * @return FieldValues
     */
    public function extra(?object $model, array $curated): array
    {
        if ($model === null) {
            return [];
        }

        $fields = [];
        foreach (get_object_vars($model) as $property => $value) {
            if (!is_string($property) || in_array($property, self::NEVER_LISTED, true) || in_array($property, $curated, true)) {
                continue;
            }
            $fields[$property] = self::field(self::label($property), $this->value($property, $value));
        }

        return $fields;
    }

    /** @return FieldValues */
    private function labelFields(?string $language, ?string $title, ?bool $default, ?bool $forced): array
    {
        return [
            'language' => self::field('Language', $this->languages->displayName(trim((string) $language))),
            'title' => self::field('Title', $title),
            'default' => self::field('Default', self::yesNo($default)),
            'forced' => self::field('Forced', self::yesNo($forced)),
        ];
    }

    /** A stored value as the field view words it, chosen by its type and its property name. */
    private function value(string $property, mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => self::yesNo($value),
            // MediaInfo reports a decoder buffer in bits, so it reads as a plain number.
            is_int($value) && $property === 'bufferSize' => CountFormatter::format($value),
            is_int($value) && str_ends_with($property, 'Size') => $value > 0 ? $this->bytes->format($value) : '',
            is_int($value) && stripos($property, 'bitRate') !== false => BitrateFormatter::format($value),
            is_int($value) && $property === 'samplingRate' => number_format($value / 1000, 1) . ' kHz',
            is_int($value) && str_ends_with($property, 'Count') => CountFormatter::format($value),
            is_int($value) => (string) $value,
            is_float($value) && in_array($property, ['delay', 'videoDelay'], true) => self::milliseconds($value),
            is_float($value) && $property === 'duration' => self::number($value, 3) . ' s',
            is_float($value) && in_array($property, ['frameRate', 'frameRateOriginal'], true) => self::number($value, 3) . ' fps',
            is_float($value) => self::number($value, 3),
            is_string($value) => trim($value),
            default => '',
        };
    }

    /** `formatSettingsCabac` as `Format settings CABAC`. */
    private static function label(string $property): string
    {
        if (isset(self::PROPERTY_LABELS[$property])) {
            return self::PROPERTY_LABELS[$property];
        }
        $words = preg_split('/(?<=[a-z0-9])(?=[A-Z])/', $property) ?: [$property];
        $words = array_map(static fn(string $word): string => self::LABEL_WORDS[strtolower($word)] ?? strtolower($word), $words);

        return ucfirst(implode(' ', $words));
    }

    /** @return array{label: string, value: string} */
    private static function field(string $label, ?string $value): array
    {
        return ['label' => $label, 'value' => trim((string) $value)];
    }

    private static function yesNo(?bool $value): string
    {
        return $value === null ? '' : ($value ? 'Yes' : 'No');
    }

    /** `3`, or `3 of 14` when the total is known. */
    private static function position(?int $position, ?int $total): string
    {
        if ($position === null) {
            return '';
        }

        return $total !== null && $total > 0 ? $position . ' of ' . $total : (string) $position;
    }

    private static function milliseconds(float $seconds): string
    {
        return (string) (int) round($seconds * 1000) . ' ms';
    }

    /** The muxing application without its release code name, such as `mkvmerge v97.0 64-bit`. */
    private static function application(?string $application): string
    {
        return trim((string) preg_replace('/\s*\([^)]*\)/', '', trim((string) $application)));
    }

    /** A decimal without trailing zeros, such as `23.976` or `2.4`. */
    private static function number(float $value, int $decimals): string
    {
        return rtrim(rtrim(number_format($value, $decimals, '.', ''), '0'), '.');
    }
}
