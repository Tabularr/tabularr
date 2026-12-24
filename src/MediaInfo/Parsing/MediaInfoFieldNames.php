<?php

declare(strict_types=1);

namespace App\MediaInfo\Parsing;

/**
 * The MediaInfo key behind each stored `mediainfo_*_tracks` column, per track kind.
 *
 * Three readers agree through this map. {@see MediaInfoJsonParser} keeps these keys out of
 * `misc`, because each lands in its column. {@see \App\MediaInfo\Services\FilterEvaluator}
 * reads each column back under its MediaInfo key, so a task filter such as
 * `mediainfo:Video.HDR_Format~Dolby` reaches every stored field. The manual's MediaInfo
 * field reference names each column's key from here.
 *
 * A column the app works out rather than reads is absent: `stream_kind_order`,
 * `language_normalized`, `video.resolution` and `audio.has_replay_gain`. Each model's
 * `fromMediaInfoTrack()` reads the same keys, and `MediaInfoFieldNamesTest` holds the two
 * together and every column to the fresh schema.
 */
final class MediaInfoFieldNames
{
    /** @var array<string, string> */
    public const array GENERAL = [
        'UniqueID'                    => 'unique_id',
        'VideoCount'                  => 'video_count',
        'AudioCount'                  => 'audio_count',
        'TextCount'                   => 'text_count',
        'ImageCount'                  => 'image_count',
        'MenuCount'                   => 'menu_count',
        'OtherCount'                  => 'other_count',
        'FileExtension'               => 'file_extension',
        'Format'                      => 'format',
        'Format_Version'              => 'format_version',
        'Format_Profile'              => 'format_profile',
        'CodecID'                     => 'codec_id',
        'CodecID_Compatible'          => 'codec_id_compatible',
        'FileSize'                    => 'file_size',
        'Duration'                    => 'duration',
        'OverallBitRate_Mode'         => 'overall_bit_rate_mode',
        'OverallBitRate'              => 'overall_bit_rate',
        'FrameRate'                   => 'frame_rate',
        'FrameCount'                  => 'frame_count',
        'StreamSize'                  => 'stream_size',
        'HeaderSize'                  => 'header_size',
        'DataSize'                    => 'data_size',
        'FooterSize'                  => 'footer_size',
        'IsStreamable'                => 'is_streamable',
        'Title'                       => 'title',
        'Encoded_Date'                => 'encoded_date',
        'Tagged_Date'                 => 'tagged_date',
        'Encoded_Application'         => 'encoded_application',
        'Encoded_Application_Name'    => 'encoded_application_name',
        'Encoded_Application_Version' => 'encoded_application_version',
        'Encoded_Library'             => 'encoded_library',
        'Encoded_Library_Name'        => 'encoded_library_name',
    ];

    /** @var array<string, string> */
    public const array VIDEO = [
        'StreamOrder'                       => 'stream_order',
        'ID'                                => 'track_id',
        'UniqueID'                          => 'unique_id',
        'Format'                            => 'format',
        'Format_Profile'                    => 'format_profile',
        'Format_Level'                      => 'format_level',
        'Format_Tier'                       => 'format_tier',
        'HDR_Format'                        => 'hdr_format',
        'HDR_Format_Compatibility'          => 'hdr_format_compatibility',
        'HDR_Format_Profile'                => 'hdr_format_profile',
        'HDR_Format_Version'                => 'hdr_format_version',
        'HDR_Format_Level'                  => 'hdr_format_level',
        'HDR_Format_Settings'               => 'hdr_format_settings',
        'CodecID'                           => 'codec_id',
        'Format_Settings_CABAC'             => 'format_settings_cabac',
        'Format_Settings_RefFrames'         => 'format_settings_ref_frames',
        'Format_Settings_SliceCount'        => 'format_settings_slice_count',
        'Format_Settings_GOP'               => 'format_settings_gop',
        'Duration'                          => 'duration',
        'BitRate_Mode'                      => 'bit_rate_mode',
        'BitRate'                           => 'bit_rate',
        'BitRate_Nominal'                   => 'bit_rate_nominal',
        'BitRate_Maximum'                   => 'bit_rate_maximum',
        'BufferSize'                        => 'buffer_size',
        'Width'                             => 'width',
        'Height'                            => 'height',
        'Sampled_Width'                     => 'sampled_width',
        'Sampled_Height'                    => 'sampled_height',
        'Stored_Width'                      => 'stored_width',
        'Stored_Height'                     => 'stored_height',
        'PixelAspectRatio'                  => 'pixel_aspect_ratio',
        'DisplayAspectRatio'                => 'display_aspect_ratio',
        'Rotation'                          => 'rotation',
        'FrameRate_Mode'                    => 'frame_rate_mode',
        'FrameRate_Mode_Original'           => 'frame_rate_mode_original',
        'FrameRate'                         => 'frame_rate',
        'FrameRate_Original'                => 'frame_rate_original',
        'FrameRate_Num'                     => 'frame_rate_num',
        'FrameRate_Den'                     => 'frame_rate_den',
        'FrameCount'                        => 'frame_count',
        'ColorSpace'                        => 'color_space',
        'ChromaSubsampling'                 => 'chroma_subsampling',
        'ChromaSubsampling_Position'        => 'chroma_subsampling_position',
        'BitDepth'                          => 'bit_depth',
        'Compression_Mode'                  => 'compression_mode',
        'ScanType'                          => 'scan_type',
        'Delay'                             => 'delay',
        'Delay_Source'                      => 'delay_source',
        'StreamSize'                        => 'stream_size',
        'Title'                             => 'title',
        'Encoded_Library'                   => 'encoded_library',
        'Encoded_Library_Name'              => 'encoded_library_name',
        'Encoded_Library_Version'           => 'encoded_library_version',
        'Encoded_Library_Settings'          => 'encoded_library_settings',
        'Language'                          => 'language',
        'Encoded_Date'                      => 'encoded_date',
        'Tagged_Date'                       => 'tagged_date',
        'Default'                           => 'default',
        'Forced'                            => 'forced',
        'colour_range'                      => 'colour_range',
        'colour_range_Source'               => 'colour_range_source',
        'colour_description_present'        => 'colour_description_present',
        'colour_description_present_Source' => 'colour_description_present_source',
        'colour_primaries'                  => 'colour_primaries',
        'colour_primaries_Source'           => 'colour_primaries_source',
        'transfer_characteristics'          => 'transfer_characteristics',
        'transfer_characteristics_Source'   => 'transfer_characteristics_source',
        'matrix_coefficients'               => 'matrix_coefficients',
        'matrix_coefficients_Source'        => 'matrix_coefficients_source',
    ];

    /**
     * `BitRate_Mode` fills `bit_rate_mode`, which {@see \App\MediaInfo\MediaInfoDerivation}
     * takes from an Opus track's encoder options, since MediaInfo reports no mode for Opus.
     *
     * @var array<string, string>
     */
    public const array AUDIO = [
        'StreamOrder'                => 'stream_order',
        'ID'                         => 'track_id',
        'UniqueID'                   => 'unique_id',
        'Format'                     => 'format',
        'Format_Version'             => 'format_version',
        'Format_Profile'             => 'format_profile',
        'Format_Settings_Mode'       => 'format_settings_mode',
        'Format_Settings_SBR'        => 'format_settings_sbr',
        'Format_Commercial_IfAny'    => 'format_commercial_if_any',
        'Format_Settings_Endianness' => 'format_settings_endianness',
        'Format_AdditionalFeatures'  => 'format_additional_features',
        'CodecID'                    => 'codec_id',
        'Duration'                   => 'duration',
        'BitRate_Mode'               => 'bit_rate_mode',
        'BitRate'                    => 'bit_rate',
        'BitRate_Nominal'            => 'bit_rate_nominal',
        'BitRate_Maximum'            => 'bit_rate_maximum',
        'BitRate_Minimum'            => 'bit_rate_minimum',
        'Channels'                   => 'channels',
        'ChannelPositions'           => 'channel_positions',
        'ChannelLayout'              => 'channel_layout',
        'SamplesPerFrame'            => 'samples_per_frame',
        'SamplingRate'               => 'sampling_rate',
        'SamplingCount'              => 'sampling_count',
        'FrameRate'                  => 'frame_rate',
        'FrameCount'                 => 'frame_count',
        'BitDepth'                   => 'bit_depth',
        'Compression_Mode'           => 'compression_mode',
        'Delay'                      => 'delay',
        'Delay_Source'               => 'delay_source',
        'Video_Delay'                => 'video_delay',
        'StreamSize'                 => 'stream_size',
        'Title'                      => 'title',
        'Encoded_Library'            => 'encoded_library',
        'Encoded_Library_Settings'   => 'encoded_library_settings',
        'Language'                   => 'language',
        'ServiceKind'                => 'service_kind',
        'Encoded_Date'               => 'encoded_date',
        'Tagged_Date'                => 'tagged_date',
        'Default'                    => 'default',
        'Forced'                     => 'forced',
    ];

    /** @var array<string, string> */
    public const array TEXT = [
        'StreamOrder'      => 'stream_order',
        'ID'               => 'track_id',
        'UniqueID'         => 'unique_id',
        'Format'           => 'format',
        'CodecID'          => 'codec_id',
        'Duration'         => 'duration',
        'BitRate'          => 'bit_rate',
        'FrameRate'        => 'frame_rate',
        'FrameCount'       => 'frame_count',
        'ElementCount'     => 'element_count',
        'Compression_Mode' => 'compression_mode',
        'StreamSize'       => 'stream_size',
        'Title'            => 'title',
        'Language'         => 'language',
        'ServiceKind'      => 'service_kind',
        'Default'          => 'default',
        'Forced'           => 'forced',
    ];

    /**
     * The map for a track kind by its media table group, `general`, `video`, `audio` or
     * `text`, and an empty map for any other group.
     *
     * @return array<string, string>
     */
    public static function forGroup(string $group): array
    {
        return match ($group) {
            'general' => self::GENERAL,
            'video'   => self::VIDEO,
            'audio'   => self::AUDIO,
            'text'    => self::TEXT,
            default   => [],
        };
    }

    /**
     * The model property that holds `$column`, such as `hdrFormat` for `hdr_format`.
     *
     * A filter asks it for every column of every track of every file it checks, so the name of
     * each column, of which there are a few hundred, is worked out once in a process.
     */
    public static function property(string $column): string
    {
        /** @var array<string, string> $properties */
        static $properties = [];

        return $properties[$column] ??= lcfirst(str_replace('_', '', ucwords($column, '_')));
    }

    /** The MediaInfo key that fills `$column` on the group's tracks, or null for a worked-out column. */
    public static function keyFor(string $group, string $column): ?string
    {
        $key = array_search($column, self::forGroup($group), true);

        return is_string($key) ? $key : null;
    }
}
