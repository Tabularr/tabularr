<?php

declare(strict_types=1);

namespace App\MediaInfo\Models;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\ScriptTaskApi;
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;

#[ScriptTaskApi('A record\'s audio tracks.')]
final readonly class MediaInfoAudio
{
    /** @param array<string, mixed> $extra */
    /** @param array<string, mixed> $misc */
    public function __construct(
        public ?int    $id = null,
        public int     $mediaFileId = 0,
        public ?int    $streamOrder = null,
        public ?int    $streamKindOrder = null,
        public ?int    $trackId = null,
        public ?string $uniqueId = null,
        public ?string $format = null,
        public ?string $formatVersion = null,
        public ?string $formatProfile = null,
        public ?string $formatSettingsMode = null,
        public ?string $formatSettingsSbr = null,
        public ?string $formatCommercialIfAny = null,
        public ?string $formatSettingsEndianness = null,
        public ?string $formatAdditionalFeatures = null,
        public ?string $codecId = null,
        public ?float  $duration = null,
        public ?string $bitRateMode = null,
        public ?int    $bitRate = null,
        public ?int    $bitRateNominal = null,
        public ?int    $bitRateMaximum = null,
        public ?int    $channels = null,
        public ?string $channelPositions = null,
        public ?string $channelLayout = null,
        public ?int    $samplesPerFrame = null,
        public ?int    $samplingRate = null,
        public ?int    $samplingCount = null,
        public ?float  $frameRate = null,
        public ?int    $frameCount = null,
        public ?int    $bitDepth = null,
        public ?string $compressionMode = null,
        public ?float  $delay = null,
        public ?string $delaySource = null,
        public ?float  $videoDelay = null,
        public ?int    $streamSize = null,
        public ?string $title = null,
        public ?string $encodedLibrary = null,
        public ?string $language = null,
        public ?string $languageNormalized = null,
        public ?string $serviceKind = null,
        public ?string $encodedDate = null,
        public ?string $taggedDate = null,
        public ?bool   $default = null,
        public ?bool   $forced = null,
        public ?int    $bitRateMinimum = null,
        public ?string $encodedLibrarySettings = null,
        /** @var array<string, mixed> */
        public array   $extra = [],
        public ?bool   $hasReplayGain = null,
        /** @var array<string, mixed> */
        public array   $misc = [],
        /**
         * MediaInfo's own value of each field of this track a derivation changed, by column, which
         * {@see \App\MediaInfo\MediaInfoDerivation} works the track out from again. It is empty when no
         * derivation changed a value, and on a row stored before Tabularr kept them.
         *
         * @var array<string, mixed>
         */
        public array   $given = [],
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     * @return Result<self>
     */
    public static function fromRow(array $row): Result
    {
        $problems = [];
        $extra = RowCast::jsonToMap($row['extra_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('mediainfo_audio_tracks', 'extra_json', RowCast::int($row['id'] ?? null), $problem, 'no extra fields');
        }
        $misc = RowCast::jsonToMap($row['misc_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('mediainfo_audio_tracks', 'misc_json', RowCast::int($row['id'] ?? null), $problem, 'no miscellaneous fields');
        }
        $given = RowCast::jsonToMap($row['given_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('mediainfo_audio_tracks', 'given_json', RowCast::int($row['id'] ?? null), $problem, "no values of MediaInfo's own");
        }

        $model = new self(
            id                      : RowCast::nullableInt($row['id'] ?? null),
            mediaFileId             : RowCast::int($row['media_file_id'] ?? null),
            streamOrder             : RowCast::nullableInt($row['stream_order'] ?? null),
            streamKindOrder         : RowCast::nullableInt($row['stream_kind_order'] ?? null),
            trackId                 : RowCast::nullableInt($row['track_id'] ?? null),
            uniqueId                : RowCast::nullableString($row['unique_id'] ?? null),
            format                  : RowCast::nullableString($row['format'] ?? null),
            formatVersion           : RowCast::nullableString($row['format_version'] ?? null),
            formatProfile           : RowCast::nullableString($row['format_profile'] ?? null),
            formatSettingsMode      : RowCast::nullableString($row['format_settings_mode'] ?? null),
            formatSettingsSbr       : RowCast::nullableString($row['format_settings_sbr'] ?? null),
            formatCommercialIfAny   : RowCast::nullableString($row['format_commercial_if_any'] ?? null),
            formatSettingsEndianness: RowCast::nullableString($row['format_settings_endianness'] ?? null),
            formatAdditionalFeatures: RowCast::nullableString($row['format_additional_features'] ?? null),
            codecId                 : RowCast::nullableString($row['codec_id'] ?? null),
            duration                : RowCast::nullableFloat($row['duration'] ?? null),
            bitRateMode             : RowCast::nullableString($row['bit_rate_mode'] ?? null),
            bitRate                 : RowCast::nullableInt($row['bit_rate'] ?? null),
            bitRateNominal          : RowCast::nullableInt($row['bit_rate_nominal'] ?? null),
            bitRateMaximum          : RowCast::nullableInt($row['bit_rate_maximum'] ?? null),
            channels                : RowCast::nullableInt($row['channels'] ?? null),
            channelPositions        : RowCast::nullableString($row['channel_positions'] ?? null),
            channelLayout           : RowCast::nullableString($row['channel_layout'] ?? null),
            samplesPerFrame         : RowCast::nullableInt($row['samples_per_frame'] ?? null),
            samplingRate            : RowCast::nullableInt($row['sampling_rate'] ?? null),
            samplingCount           : RowCast::nullableInt($row['sampling_count'] ?? null),
            frameRate               : RowCast::nullableFloat($row['frame_rate'] ?? null),
            frameCount              : RowCast::nullableInt($row['frame_count'] ?? null),
            bitDepth                : RowCast::nullableInt($row['bit_depth'] ?? null),
            compressionMode         : RowCast::nullableString($row['compression_mode'] ?? null),
            delay                   : RowCast::nullableFloat($row['delay'] ?? null),
            delaySource             : RowCast::nullableString($row['delay_source'] ?? null),
            videoDelay              : RowCast::nullableFloat($row['video_delay'] ?? null),
            streamSize              : RowCast::nullableInt($row['stream_size'] ?? null),
            title                   : RowCast::nullableString($row['title'] ?? null),
            encodedLibrary          : RowCast::nullableString($row['encoded_library'] ?? null),
            language                : RowCast::nullableString($row['language'] ?? null),
            languageNormalized      : RowCast::nullableString($row['language_normalized'] ?? null),
            serviceKind             : RowCast::nullableString($row['service_kind'] ?? null),
            encodedDate             : RowCast::nullableString($row['encoded_date'] ?? null),
            taggedDate              : RowCast::nullableString($row['tagged_date'] ?? null),
            default                 : RowCast::nullableBool($row['default'] ?? null),
            forced                  : RowCast::nullableBool($row['forced'] ?? null),
            bitRateMinimum          : RowCast::nullableInt($row['bit_rate_minimum'] ?? null),
            encodedLibrarySettings  : RowCast::nullableString($row['encoded_library_settings'] ?? null),
            extra                   : $extra,
            hasReplayGain           : RowCast::nullableBool($row['has_replay_gain'] ?? null),
            misc                    : $misc,
            given                         : $given,
        );
        return Result::successWithObject($model, implode(' ', $problems), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Build from a parsed MediaInfo JSON audio track.
     *
     * `$bitRateMode` is pre-derived by the parser from the Opus ENCODER_OPTIONS rule, and so
     * is `$hasReplayGain`. `$language` and `$languageNormalized` are pre-processed by
     * parseLanguage(), and `$misc` is already extracted.
     *
     * @param array<string, mixed> $track decoded MediaInfo JSON track
     * @param array<string, mixed> $extra pre-derived extra map
     * @param array<string, mixed> $misc remaining unmapped fields
     */
    public static function fromMediaInfoTrack(
        array   $track,
        int     $mediaFileId,
        int     $streamKindOrder,
        ?string $bitRateMode,
        ?string $language,
        ?string $languageNormalized,
        array   $extra,
        ?bool   $hasReplayGain,
        array   $misc,
    ): self {
        return new self(
            mediaFileId             : $mediaFileId,
            streamOrder             : Cast::toIntOrNull($track['StreamOrder'] ?? null),
            streamKindOrder         : $streamKindOrder,
            trackId                 : Cast::toIntOrNull($track['ID'] ?? null),
            uniqueId                : Cast::toStringOrNull($track['UniqueID'] ?? null),
            format                  : Cast::toStringOrNull($track['Format'] ?? null),
            formatVersion           : Cast::toStringOrNull($track['Format_Version'] ?? null),
            formatProfile           : Cast::toStringOrNull($track['Format_Profile'] ?? null),
            formatSettingsMode      : Cast::toStringOrNull($track['Format_Settings_Mode'] ?? null),
            formatSettingsSbr       : Cast::toStringOrNull($track['Format_Settings_SBR'] ?? null),
            formatCommercialIfAny   : Cast::toStringOrNull($track['Format_Commercial_IfAny'] ?? null),
            formatSettingsEndianness: Cast::toStringOrNull($track['Format_Settings_Endianness'] ?? null),
            formatAdditionalFeatures: Cast::toStringOrNull($track['Format_AdditionalFeatures'] ?? null),
            codecId                 : Cast::toStringOrNull($track['CodecID'] ?? null),
            duration                : Cast::toFloatOrNull($track['Duration'] ?? null),
            bitRateMode             : $bitRateMode,
            bitRate                 : Cast::toIntOrNull($track['BitRate'] ?? null),
            bitRateNominal          : Cast::toIntOrNull($track['BitRate_Nominal'] ?? null),
            bitRateMaximum          : Cast::toIntOrNull($track['BitRate_Maximum'] ?? null),
            channels                : Cast::toIntOrNull($track['Channels'] ?? null),
            channelPositions        : Cast::toStringOrNull($track['ChannelPositions'] ?? null),
            channelLayout           : Cast::toStringOrNull($track['ChannelLayout'] ?? null),
            samplesPerFrame         : Cast::toIntOrNull($track['SamplesPerFrame'] ?? null),
            samplingRate            : Cast::toIntOrNull($track['SamplingRate'] ?? null),
            samplingCount           : Cast::toIntOrNull($track['SamplingCount'] ?? null),
            frameRate               : Cast::toFloatOrNull($track['FrameRate'] ?? null),
            frameCount              : Cast::toIntOrNull($track['FrameCount'] ?? null),
            bitDepth                : Cast::toIntOrNull($track['BitDepth'] ?? null),
            compressionMode         : Cast::toStringOrNull($track['Compression_Mode'] ?? null),
            delay                   : Cast::toFloatOrNull($track['Delay'] ?? null),
            delaySource             : Cast::toStringOrNull($track['Delay_Source'] ?? null),
            videoDelay              : Cast::toFloatOrNull($track['Video_Delay'] ?? null),
            streamSize              : Cast::toIntOrNull($track['StreamSize'] ?? null),
            title                   : Cast::toStringOrNull($track['Title'] ?? null),
            encodedLibrary          : Cast::toStringOrNull($track['Encoded_Library'] ?? null),
            language                : $language,
            languageNormalized      : $languageNormalized,
            serviceKind             : Cast::toStringOrNull($track['ServiceKind'] ?? null),
            encodedDate             : Cast::toStringOrNull($track['Encoded_Date'] ?? null),
            taggedDate              : Cast::toStringOrNull($track['Tagged_Date'] ?? null),
            default                 : Cast::toBoolOrNull($track['Default'] ?? null),
            forced                  : Cast::toBoolOrNull($track['Forced'] ?? null),
            bitRateMinimum          : Cast::toIntOrNull($track['BitRate_Minimum'] ?? null),
            encodedLibrarySettings  : Cast::toStringOrNull($track['Encoded_Library_Settings'] ?? null),
            extra                   : $extra,
            hasReplayGain           : $hasReplayGain,
            misc                    : $misc,
        );
    }

    /**
     * A copy holding the values `$values` names by property, which only
     * {@see \App\MediaInfo\MediaInfoDerivation} gives: the values it works out and MediaInfo's own
     * values of the fields it changed.
     *
     * @param array<string, mixed> $values
     */
    public function withDerived(array $values): self
    {
        return clone($this, $values);
    }

    /**
     * A copy holding `$misc`, which the parser works out once the columns are filled.
     *
     * @param array<string, mixed> $misc
     */
    public function withMisc(array $misc): self
    {
        return clone($this, ['misc' => $misc]);
    }

    /**
     * A copy starting at `$delay` seconds with `$delaySource`, and lasting `$duration` seconds,
     * which {@see \App\MediaInfo\LateClockLength} sets from the times MediaInfo gives the track's
     * source when it gives the track no delay.
     */
    public function withSourceTimes(float $delay, ?string $delaySource, ?float $duration): self
    {
        return clone($this, ['delay' => $delay, 'delaySource' => $delaySource, 'duration' => $duration]);
    }
}
