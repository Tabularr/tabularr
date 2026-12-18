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

#[ScriptTaskApi('A record\'s video tracks.')]
final readonly class MediaInfoVideo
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
        public ?string $formatProfile = null,
        public ?string $formatLevel = null,
        public ?string $formatTier = null,
        public ?string $hdrFormat = null,
        public ?string $hdrFormatCompatibility = null,
        public ?string $hdrFormatProfile = null,
        public ?string $hdrFormatVersion = null,
        public ?string $hdrFormatLevel = null,
        public ?string $hdrFormatSettings = null,
        public ?string $formatSettingsCabac = null,
        public ?int    $formatSettingsRefFrames = null,
        public ?int    $formatSettingsSliceCount = null,
        public ?string $codecId = null,
        public ?float  $duration = null,
        public ?int    $bitRate = null,
        public ?int    $width = null,
        public ?int    $height = null,
        public ?int    $sampledWidth = null,
        public ?int    $sampledHeight = null,
        public ?float  $pixelAspectRatio = null,
        public ?float  $displayAspectRatio = null,
        public ?float  $rotation = null,
        public ?string $frameRateMode = null,
        public ?float  $frameRate = null,
        public ?int    $frameRateNum = null,
        public ?int    $frameRateDen = null,
        public ?int    $frameCount = null,
        public ?string $colorSpace = null,
        public ?string $chromaSubsampling = null,
        public ?string $chromaSubsamplingPosition = null,
        public ?int    $bitDepth = null,
        public ?string $compressionMode = null,
        public ?string $scanType = null,
        public ?float  $delay = null,
        public ?string $delaySource = null,
        public ?int    $streamSize = null,
        public ?string $title = null,
        public ?string $encodedLibrary = null,
        public ?string $encodedLibraryName = null,
        public ?string $encodedLibraryVersion = null,
        public ?string $encodedLibrarySettings = null,
        public ?string $language = null,
        public ?string $languageNormalized = null,
        public ?string $encodedDate = null,
        public ?string $taggedDate = null,
        public ?bool   $default = null,
        public ?bool   $forced = null,
        public ?string $colourRange = null,
        public ?string $colourRangeSource = null,
        public ?string $colourDescriptionPresent = null,
        public ?string $colourDescriptionPresentSource = null,
        public ?string $colourPrimaries = null,
        public ?string $colourPrimariesSource = null,
        public ?string $transferCharacteristics = null,
        public ?string $transferCharacteristicsSource = null,
        public ?string $matrixCoefficients = null,
        public ?string $matrixCoefficientsSource = null,
        public ?string $bitRateMode = null,
        public ?int    $bitRateMaximum = null,
        public ?int    $bitRateNominal = null,
        public ?int    $bufferSize = null,
        public ?string $frameRateModeOriginal = null,
        public ?float  $frameRateOriginal = null,
        public ?int    $storedWidth = null,
        public ?int    $storedHeight = null,
        public ?string $formatSettingsGop = null,
        /** @var array<string, mixed> */
        public array   $extra = [],
        /** @var array<string, mixed> */
        public array   $misc = [],
        /** The bitrate Tabularr reads for the track, as {@see \App\MediaInfo\VideoBitrate} stored it, or null before it is stored. */
        public ?int    $bitRateFigure = null,
        /** Where that bitrate comes from, a {@see \App\MediaInfo\VideoBitrateSource} value, or null for MediaInfo's own figure. */
        public ?string $bitRateFigureSource = null,
        /**
         * The program that wrote the statistics tags of the track's file, as ffprobe names it, '' when
         * ffprobe read the file and no stream names one, or null when it was not read, which MediaInfo
         * gives no field for. {@see \App\MediaInfo\VideoBitrate} reads it.
         */
        public ?string $statisticsWriter = null,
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
     * @param array<string, mixed> $row
     * @return Result<self>
     */
    public static function fromRow(array $row): Result
    {
        $problems = [];
        $extra = RowCast::jsonToMap($row['extra_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('mediainfo_video_tracks', 'extra_json', RowCast::int($row['id'] ?? null), $problem, 'no extra fields');
        }
        $misc = RowCast::jsonToMap($row['misc_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('mediainfo_video_tracks', 'misc_json', RowCast::int($row['id'] ?? null), $problem, 'no miscellaneous fields');
        }
        $given = RowCast::jsonToMap($row['given_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('mediainfo_video_tracks', 'given_json', RowCast::int($row['id'] ?? null), $problem, "no values of MediaInfo's own");
        }

        $model = new self(
            id                            : RowCast::int($row['id'] ?? null),
            mediaFileId                   : RowCast::int($row['media_file_id'] ?? null),
            streamOrder                   : RowCast::nullableInt($row['stream_order'] ?? null),
            streamKindOrder               : RowCast::nullableInt($row['stream_kind_order'] ?? null),
            trackId                       : RowCast::nullableInt($row['track_id'] ?? null),
            uniqueId                      : RowCast::nullableString($row['unique_id'] ?? null),
            format                        : RowCast::nullableString($row['format'] ?? null),
            formatProfile                 : RowCast::nullableString($row['format_profile'] ?? null),
            formatLevel                   : RowCast::nullableString($row['format_level'] ?? null),
            formatTier                    : RowCast::nullableString($row['format_tier'] ?? null),
            hdrFormat                     : RowCast::nullableString($row['hdr_format'] ?? null),
            hdrFormatCompatibility        : RowCast::nullableString($row['hdr_format_compatibility'] ?? null),
            hdrFormatProfile              : RowCast::nullableString($row['hdr_format_profile'] ?? null),
            hdrFormatVersion              : RowCast::nullableString($row['hdr_format_version'] ?? null),
            hdrFormatLevel                : RowCast::nullableString($row['hdr_format_level'] ?? null),
            hdrFormatSettings             : RowCast::nullableString($row['hdr_format_settings'] ?? null),
            formatSettingsCabac           : RowCast::nullableString($row['format_settings_cabac'] ?? null),
            formatSettingsRefFrames       : RowCast::nullableInt($row['format_settings_ref_frames'] ?? null),
            formatSettingsSliceCount      : RowCast::nullableInt($row['format_settings_slice_count'] ?? null),
            codecId                       : RowCast::nullableString($row['codec_id'] ?? null),
            duration                      : RowCast::nullableFloat($row['duration'] ?? null),
            bitRate                       : RowCast::nullableInt($row['bit_rate'] ?? null),
            width                         : RowCast::nullableInt($row['width'] ?? null),
            height                        : RowCast::nullableInt($row['height'] ?? null),
            sampledWidth                  : RowCast::nullableInt($row['sampled_width'] ?? null),
            sampledHeight                 : RowCast::nullableInt($row['sampled_height'] ?? null),
            pixelAspectRatio              : RowCast::nullableFloat($row['pixel_aspect_ratio'] ?? null),
            displayAspectRatio            : RowCast::nullableFloat($row['display_aspect_ratio'] ?? null),
            rotation                      : RowCast::nullableFloat($row['rotation'] ?? null),
            frameRateMode                 : RowCast::nullableString($row['frame_rate_mode'] ?? null),
            frameRate                     : RowCast::nullableFloat($row['frame_rate'] ?? null),
            frameRateNum                  : RowCast::nullableInt($row['frame_rate_num'] ?? null),
            frameRateDen                  : RowCast::nullableInt($row['frame_rate_den'] ?? null),
            frameCount                    : RowCast::nullableInt($row['frame_count'] ?? null),
            colorSpace                    : RowCast::nullableString($row['color_space'] ?? null),
            chromaSubsampling             : RowCast::nullableString($row['chroma_subsampling'] ?? null),
            chromaSubsamplingPosition     : RowCast::nullableString($row['chroma_subsampling_position'] ?? null),
            bitDepth                      : RowCast::nullableInt($row['bit_depth'] ?? null),
            compressionMode               : RowCast::nullableString($row['compression_mode'] ?? null),
            scanType                      : RowCast::nullableString($row['scan_type'] ?? null),
            delay                         : RowCast::nullableFloat($row['delay'] ?? null),
            delaySource                   : RowCast::nullableString($row['delay_source'] ?? null),
            streamSize                    : RowCast::nullableInt($row['stream_size'] ?? null),
            title                         : RowCast::nullableString($row['title'] ?? null),
            encodedLibrary                : RowCast::nullableString($row['encoded_library'] ?? null),
            encodedLibraryName            : RowCast::nullableString($row['encoded_library_name'] ?? null),
            encodedLibraryVersion         : RowCast::nullableString($row['encoded_library_version'] ?? null),
            encodedLibrarySettings        : RowCast::nullableString($row['encoded_library_settings'] ?? null),
            language                      : RowCast::nullableString($row['language'] ?? null),
            languageNormalized            : RowCast::nullableString($row['language_normalized'] ?? null),
            encodedDate                   : RowCast::nullableString($row['encoded_date'] ?? null),
            taggedDate                    : RowCast::nullableString($row['tagged_date'] ?? null),
            default                       : RowCast::nullableBool($row['default'] ?? null),
            forced                        : RowCast::nullableBool($row['forced'] ?? null),
            colourRange                   : RowCast::nullableString($row['colour_range'] ?? null),
            colourRangeSource             : RowCast::nullableString($row['colour_range_source'] ?? null),
            colourDescriptionPresent      : RowCast::nullableString($row['colour_description_present'] ?? null),
            colourDescriptionPresentSource: RowCast::nullableString($row['colour_description_present_source'] ?? null),
            colourPrimaries               : RowCast::nullableString($row['colour_primaries'] ?? null),
            colourPrimariesSource         : RowCast::nullableString($row['colour_primaries_source'] ?? null),
            transferCharacteristics       : RowCast::nullableString($row['transfer_characteristics'] ?? null),
            transferCharacteristicsSource : RowCast::nullableString($row['transfer_characteristics_source'] ?? null),
            matrixCoefficients            : RowCast::nullableString($row['matrix_coefficients'] ?? null),
            matrixCoefficientsSource      : RowCast::nullableString($row['matrix_coefficients_source'] ?? null),
            bitRateMode                   : RowCast::nullableString($row['bit_rate_mode'] ?? null),
            bitRateMaximum                : RowCast::nullableInt($row['bit_rate_maximum'] ?? null),
            bitRateNominal                : RowCast::nullableInt($row['bit_rate_nominal'] ?? null),
            bufferSize                    : RowCast::nullableInt($row['buffer_size'] ?? null),
            frameRateModeOriginal         : RowCast::nullableString($row['frame_rate_mode_original'] ?? null),
            frameRateOriginal             : RowCast::nullableFloat($row['frame_rate_original'] ?? null),
            storedWidth                   : RowCast::nullableInt($row['stored_width'] ?? null),
            storedHeight                  : RowCast::nullableInt($row['stored_height'] ?? null),
            formatSettingsGop             : RowCast::nullableString($row['format_settings_gop'] ?? null),
            extra                         : $extra,
            misc                          : $misc,
            bitRateFigure                 : RowCast::nullableInt($row['bit_rate_figure'] ?? null),
            bitRateFigureSource           : RowCast::nullableString($row['bit_rate_figure_source'] ?? null),
            // '' is an answer, a file read with no writer named, so it stays '' rather than null.
            statisticsWriter              : isset($row['statistics_writer']) ? RowCast::string($row['statistics_writer']) : null,
            given                         : $given,
        );
        return Result::successWithObject($model, implode(' ', $problems), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, mixed> $track
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $misc
     */
    public static function fromMediaInfoTrack(
        array   $track,
        int     $mediaFileId,
        int     $streamKindOrder,
        ?string $language,
        ?string $languageNormalized,
        array   $extra,
        array   $misc,
    ): self {
        return new self(
            mediaFileId                   : $mediaFileId,
            streamKindOrder               : $streamKindOrder,
            streamOrder                   : Cast::toIntOrNull($track['StreamOrder'] ?? null),
            trackId                       : Cast::toIntOrNull($track['ID'] ?? null),
            uniqueId                      : Cast::toStringOrNull($track['UniqueID'] ?? null),
            format                        : Cast::toStringOrNull($track['Format'] ?? null),
            formatProfile                 : Cast::toStringOrNull($track['Format_Profile'] ?? null),
            formatLevel                   : Cast::toStringOrNull($track['Format_Level'] ?? null),
            formatTier                    : Cast::toStringOrNull($track['Format_Tier'] ?? null),
            hdrFormat                     : Cast::toStringOrNull($track['HDR_Format'] ?? null),
            hdrFormatCompatibility        : Cast::toStringOrNull($track['HDR_Format_Compatibility'] ?? null),
            hdrFormatProfile              : Cast::toStringOrNull($track['HDR_Format_Profile'] ?? null),
            hdrFormatVersion              : Cast::toStringOrNull($track['HDR_Format_Version'] ?? null),
            hdrFormatLevel                : Cast::toStringOrNull($track['HDR_Format_Level'] ?? null),
            hdrFormatSettings             : Cast::toStringOrNull($track['HDR_Format_Settings'] ?? null),
            formatSettingsCabac           : Cast::toStringOrNull($track['Format_Settings_CABAC'] ?? null),
            formatSettingsRefFrames       : Cast::toIntOrNull($track['Format_Settings_RefFrames'] ?? null),
            formatSettingsSliceCount      : Cast::toIntOrNull($track['Format_Settings_SliceCount'] ?? null),
            codecId                       : Cast::toStringOrNull($track['CodecID'] ?? null),
            duration                      : Cast::toFloatOrNull($track['Duration'] ?? null),
            bitRate                       : Cast::toIntOrNull($track['BitRate'] ?? null),
            width                         : Cast::toIntOrNull($track['Width'] ?? null),
            height                        : Cast::toIntOrNull($track['Height'] ?? null),
            sampledWidth                  : Cast::toIntOrNull($track['Sampled_Width'] ?? null),
            sampledHeight                 : Cast::toIntOrNull($track['Sampled_Height'] ?? null),
            pixelAspectRatio              : Cast::toFloatOrNull($track['PixelAspectRatio'] ?? null),
            displayAspectRatio            : Cast::toFloatOrNull($track['DisplayAspectRatio'] ?? null),
            rotation                      : Cast::toFloatOrNull($track['Rotation'] ?? null),
            frameRateMode                 : Cast::toStringOrNull($track['FrameRate_Mode'] ?? null),
            frameRate                     : Cast::toFloatOrNull($track['FrameRate'] ?? null),
            frameRateNum                  : Cast::toIntOrNull($track['FrameRate_Num'] ?? null),
            frameRateDen                  : Cast::toIntOrNull($track['FrameRate_Den'] ?? null),
            frameCount                    : Cast::toIntOrNull($track['FrameCount'] ?? null),
            colorSpace                    : Cast::toStringOrNull($track['ColorSpace'] ?? null),
            chromaSubsampling             : Cast::toStringOrNull($track['ChromaSubsampling'] ?? null),
            chromaSubsamplingPosition     : Cast::toStringOrNull($track['ChromaSubsampling_Position'] ?? null),
            bitDepth                      : Cast::toIntOrNull($track['BitDepth'] ?? null),
            compressionMode               : Cast::toStringOrNull($track['Compression_Mode'] ?? null),
            scanType                      : Cast::toStringOrNull($track['ScanType'] ?? null),
            delay                         : Cast::toFloatOrNull($track['Delay'] ?? null),
            delaySource                   : Cast::toStringOrNull($track['Delay_Source'] ?? null),
            streamSize                    : Cast::toIntOrNull($track['StreamSize'] ?? null),
            title                         : Cast::toStringOrNull($track['Title'] ?? null),
            encodedLibrary                : Cast::toStringOrNull($track['Encoded_Library'] ?? null),
            encodedLibraryName            : Cast::toStringOrNull($track['Encoded_Library_Name'] ?? null),
            encodedLibraryVersion         : Cast::toStringOrNull($track['Encoded_Library_Version'] ?? null),
            encodedLibrarySettings        : Cast::toStringOrNull($track['Encoded_Library_Settings'] ?? null),
            encodedDate                   : Cast::toStringOrNull($track['Encoded_Date'] ?? null),
            taggedDate                    : Cast::toStringOrNull($track['Tagged_Date'] ?? null),
            default                       : Cast::toBoolOrNull($track['Default'] ?? null),
            forced                        : Cast::toBoolOrNull($track['Forced'] ?? null),
            colourRange                   : Cast::toStringOrNull($track['colour_range'] ?? null),
            colourRangeSource             : Cast::toStringOrNull($track['colour_range_Source'] ?? null),
            colourDescriptionPresent      : Cast::toStringOrNull($track['colour_description_present'] ?? null),
            colourDescriptionPresentSource: Cast::toStringOrNull($track['colour_description_present_Source'] ?? null),
            colourPrimaries               : Cast::toStringOrNull($track['colour_primaries'] ?? null),
            colourPrimariesSource         : Cast::toStringOrNull($track['colour_primaries_Source'] ?? null),
            transferCharacteristics       : Cast::toStringOrNull($track['transfer_characteristics'] ?? null),
            transferCharacteristicsSource : Cast::toStringOrNull($track['transfer_characteristics_Source'] ?? null),
            matrixCoefficients            : Cast::toStringOrNull($track['matrix_coefficients'] ?? null),
            matrixCoefficientsSource      : Cast::toStringOrNull($track['matrix_coefficients_Source'] ?? null),
            bitRateMode                   : Cast::toStringOrNull($track['BitRate_Mode'] ?? null),
            bitRateMaximum                : Cast::toIntOrNull($track['BitRate_Maximum'] ?? null),
            bitRateNominal                : Cast::toIntOrNull($track['BitRate_Nominal'] ?? null),
            bufferSize                    : Cast::toIntOrNull($track['BufferSize'] ?? null),
            frameRateModeOriginal         : Cast::toStringOrNull($track['FrameRate_Mode_Original'] ?? null),
            frameRateOriginal             : Cast::toFloatOrNull($track['FrameRate_Original'] ?? null),
            storedWidth                   : Cast::toIntOrNull($track['Stored_Width'] ?? null),
            storedHeight                  : Cast::toIntOrNull($track['Stored_Height'] ?? null),
            formatSettingsGop             : Cast::toStringOrNull($track['Format_Settings_GOP'] ?? null),
            language                      : $language,
            languageNormalized            : $languageNormalized,
            extra                         : $extra,
            misc                          : $misc,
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

    /**
     * A copy whose file's statistics tags `$writer` wrote, as ffprobe names it, or '' when the file
     * was read and its streams name no writer, which {@see \App\MediaInfo\VideoBitrate} reads.
     */
    public function withStatisticsWriter(string $writer): self
    {
        return clone($this, ['statisticsWriter' => $writer]);
    }

    /** A copy holding `$frameCount` frames, which {@see \App\MediaInfo\LateClockLength} counts from the track's own length. */
    public function withFrameCount(?int $frameCount): self
    {
        return clone($this, ['frameCount' => $frameCount]);
    }
}
