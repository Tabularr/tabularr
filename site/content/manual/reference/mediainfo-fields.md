---
title: MediaInfo fields
description: Every MediaInfo field Tabularr stores for a file, whether it is a column, whether the Media Table and a task condition can filter on it, and the fields kept only in the Misc document.
order: 3
where:
  - Media Table, Columns
  - Media Table, Filters
covers:
  - src/MediaTable/Fields/MediaColumnReferenceCatalog.php
  - src/MediaTable/Fields/MediaTableMetadata.php
  - src/MediaInfo/Parsing/MediaInfoFieldNames.php
  - src/MediaInfo/Parsing/MediaInfoJsonParser.php
  - src/MediaInfo/Services/FilterEvaluator.php
  - src/MediaInfo/Filter/FilterSqlCompiler.php
---

When Tabularr reads a file with MediaInfo, it keeps one row for the file as a whole, the General row, and one row for each video, audio, and subtitle track. Each field Tabularr knows lands in a field of its own, which can be a column of the *Media Table*. Whatever else MediaInfo reports lands in two documents on the same row:

- Misc holds every named MediaInfo field Tabularr has no field for, such as `MaxCLL` on an HDR video track.
- Extra holds the tags MediaInfo itself has no name for, such as a container's `ENCODER_OPTIONS`.

A value its field cannot hold stays in Misc too, such as a `BufferSize` of `30000000 / 30000000` where the field takes one number. The file's dates on disk, `File_Created_Date` and `File_Modified_Date`, are the one thing left out, because they describe the copy rather than the media. When an update gives a field a column of its own, Tabularr moves the field out of Misc into its column in the background after the update, without reading the files again.

The General *Duration* and each subtitle track's *Duration* are the length the video plays for. A video cut out of a longer recording can keep that recording's clock, so its picture and sound start at 10 minutes. When the file's length holds that start as well, as an MKV that FFmpeg wrote does, Tabularr takes the start off, so 9 minutes 35 seconds of film reads 9:35 rather than 19:35, and the General *Overall Bit Rate* is the file's size over that length. The start is the earliest *Delay* of the video and audio tracks, from half a second on. MediaInfo gives an MP4 whose edit list starts late no *Delay*, and gives the start and each track's own length only as *Source_Delay* and *Source_Duration*, so Tabularr shows those as the track's *Delay* and *Duration*.

Tabularr works out these lengths and starts, the frame counts, the video's bitrate, each track's *Language Normalized*, and whether an audio track has ReplayGain from what MediaInfo gave, and keeps what MediaInfo itself gave beside them. MediaInfo gives an Opus audio track no *Bit Rate Mode*, so Tabularr works it out the same way from the encoder options the file records, such as `--hard-cbr` for a constant bitrate. A track whose encoder options are those of opusenc, the encoder of the Opus tools, and name no mode, such as `--bitrate 192` alone, gets a variable bitrate, because opusenc's manual says `--vbr` is its default, and a track whose file records no encoder options keeps an empty *Bit Rate Mode*, because nothing in the file says how it was encoded. When an update changes how Tabularr works one of them out, it works it out again for every file in the background, without reading the files again, and until it has, the *Media Table* shows the stored value faded and a filter leaves the file out, as [Filters](../media-table/filters.md#a-value-tabularr-is-working-out-again) says. A task reads the value as the new rules work it out.

This page lists every field by track kind, then the keys the two documents held in a measured library. The tables are generated from Tabularr's field catalog, so they change with it.

## Three ways to use a field

| Use | Where | What it reaches |
|---|---|---|
| A column | The *Column Preset Builder*, as [Columns](../media-table/columns.md) shows | Every field the tables mark as a column. The *Misc (JSON)* and *Extra (JSON)* columns show the whole document |
| A *Media Table* filter | The *Filter Preset Builder*, as [Filters](../media-table/filters.md) shows | Every column but the *Not Sent by Tabularr* columns of the Plex groups and the *Title* group's *Episode Order*, which Tabularr works out after it reads a page. [Filter conditions](filter-conditions.md) lists the operators each one takes |
| A task condition | `--filters` on a task run from the command line | Every field the tables give a condition name, and every key in Misc and Extra by its name |

### Filter on a Misc or Extra key in the Media Table

The *Misc (JSON)* and *Extra (JSON)* fields take *contains*, *does not contain*, *is empty*, and *is not empty*, and search the stored document as text. A key in double quotes matches the key, so *Misc (JSON)* *contains* `"MaxCLL"` finds the video tracks that carry a MaxCLL. A key and its value match one value exactly, as `"MaxCLL":"1000"`, written as the *Misc (JSON)* column shows it. A range, such as a MaxCLL over 1000, needs a task condition or a column of its own.

A General *Misc (JSON)* or *Extra (JSON)* cell shows the first 512 characters of the document. A filter reads the whole of it.

### Write a task condition

A condition reads `mediainfo:` and then the track, the field, an operator, and a value, such as `mediainfo:Video.HDR_Format~Dolby Vision`. A command-line run passes each one with `--filters`, and a file must pass every condition to be processed. A file that fails or passes a condition on a field a fast MediaInfo read can store differently, such as an audio track's commercial name, only because of a fast read waits for its *Detailed MediaInfo* rather than being excluded or processed, as [Read Detailed MediaInfo](../system-tasks/read-detailed-mediainfo.md#a-task-says-it-cannot-act-on-a-file-yet) describes.

- The track is `General`, `Video`, `Audio`, or `Text`, which is MediaInfo's name for a subtitle track. `Audio[2]` reads the second audio track, `Audio[*]` passes when any audio track does, and `Audio` alone reads the first. A numbered track the file lacks, such as `Audio[3]` on a file with two, passes no condition.
- The field is its MediaInfo name, as the tables list it, in any case. A field the track does not hold reads as empty, and so does every field of a kind the file has no track of. So `mediainfo:Video.HDR_Format=` passes a video with no HDR, and a file with no video. A field Tabularr works out from others, such as *Resolution*, has no MediaInfo name, and a condition reads the fields it comes from instead.
- A music file's tags that fill the *Music Tags* source, such as `Album` and `Genre`, are kept out of Misc, so a condition reads them as empty.
- The value is compared with what Tabularr stored: a duration in seconds, a size in bytes, a bit rate in bits per second, and `Yes` or `No` for a yes-or-no field. A Misc or Extra value is the text MediaInfo wrote, and its form depends on the MediaInfo release. MediaInfo 26.01 writes `MaxCLL` as `1000`, which a range compares as a number. MediaInfo 25.04, the release Debian 13 installs, writes `1000 cd/m2`, which only `~` and `!~` match.

| Operator | Passes when the field |
|---|---|
| `=` | Equals the value, ignoring case. Two numbers compare as numbers, so `24` equals `24.000` |
| `!=` | Does not equal the value, ignoring case |
| `==` | Equals the value exactly, case included |
| `!==` | Does not equal the value exactly |
| `>`, `>=`, `<`, `<=` | Is a number above, at least, below, or at most the value. Text never passes |
| `~` | Contains the value, ignoring case |
| `!~` | Does not contain the value, ignoring case |

A condition that ends in `:print` adds the value it matched to the run's results.

#### Language

`=`, `==`, `!=`, and `!==` on a *Language* field compare languages, as the tasks' language options do. A two-letter code, a three-letter code, and an English name all name one language, so `Audio.Language=en`, `Audio.Language=eng`, and `Audio.Language=English` pass the same tracks: those tagged `en`, `eng`, `English`, `Eng.`, and a regional tag such as `en-US` or `en-GB`. A regional code passes only its region, so `Audio.Language=en-US` passes `en-US` and not `en` or `en-GB`. An empty value, or `und`, MediaInfo's undetermined, passes a track with no language tag, so `Audio[*].Language=` finds the files with an untagged audio track. A code Tabularr does not know, such as `mul`, passes only that code and its regions. `!=` passes every track the same `=` does not.

`~` and `!~` look for text in the tag as stored, ignoring case, so `Audio.Language~-US` finds the tracks of any language tagged for the United States. They do not compare languages: `Audio.Language~eng` does not pass a track tagged `en`, and `Audio.Language~en` also passes `French`, so use `=` to match a language.

A run on a library folder, or on every library, with a condition on a field the tables list takes its files from the library database: only the files whose stored values can pass are tested, which spares a walk of the whole folder. A file copied in since the last scan is not tested until a scan lists it, so name the file itself, scan first, or set *File List Source* to *Disk*. A run a trigger starts walks the folder. A condition on a Misc or Extra key leaves the file list to the folder, and a run on a folder outside every library walks the folder.

## Ask for a field to become a column

A field kept only in Misc can be shown and searched, and a column of its own adds the rest: sorting, ranges, and value lists in the *Media Table*, plus a value per track in the cell. Promoting one adds a column to the database, so it starts as a feature request on the project's issue tracker, which the maintainer agrees to before any work.

A request is quick to agree to when it says:

1. The track kind and the key, exactly as this page lists it, such as `MaxCLL` on Video.
2. Two or three values from your own files. The *Misc (JSON)* column on that track kind shows them.
3. How many of your files carry it. A filter on *Misc (JSON)* *contains* `"MaxCLL"` counts them, and the count shows under the table.
4. What you would do with it, such as sorting your HDR films by peak brightness or finding the tracks above a level.

A key under Extra is the same request. A key this page does not list may still be in your own files, since every file carries what its encoder wrote, and a filter on its name finds it.

## General

The file as a whole, one row per file. MediaInfo calls it the General track, and the *Media Table* lists its fields under *Container*.

| Field | Key | Column | *Media Table* filter | Task condition |
|---|---|---|---|---|
| Video Count | `general.video_count` | Yes | Yes | `General.VideoCount` |
| Audio Count | `general.audio_count` | Yes | Yes | `General.AudioCount` |
| Text Count | `general.text_count` | Yes | Yes | `General.TextCount` |
| Image Count | `general.image_count` | Yes | Yes | `General.ImageCount` |
| Menu Count | `general.menu_count` | Yes | Yes | `General.MenuCount` |
| Other Count | `general.other_count` | Yes | Yes | `General.OtherCount` |
| File Extension | `general.file_extension` | Yes | Yes | `General.FileExtension` |
| Format | `general.format` | Yes | Yes | `General.Format` |
| Format Version | `general.format_version` | Yes | Yes | `General.Format_Version` |
| Format Profile | `general.format_profile` | Yes | Yes | `General.Format_Profile` |
| Codec ID | `general.codec_id` | Yes | Yes | `General.CodecID` |
| Codec ID Compatible | `general.codec_id_compatible` | Yes | Yes | `General.CodecID_Compatible` |
| File Size | `general.file_size` | Yes | Yes | `General.FileSize` |
| Duration | `general.duration` | Yes | Yes | `General.Duration` |
| Overall Bit Rate Mode | `general.overall_bit_rate_mode` | Yes | Yes | `General.OverallBitRate_Mode` |
| Overall Bit Rate | `general.overall_bit_rate` | Yes | Yes | `General.OverallBitRate` |
| Frame Rate | `general.frame_rate` | Yes | Yes | `General.FrameRate` |
| Frame Count | `general.frame_count` | Yes | Yes | `General.FrameCount` |
| Stream Size | `general.stream_size` | Yes | Yes | `General.StreamSize` |
| Header Size | `general.header_size` | Yes | Yes | `General.HeaderSize` |
| Data Size | `general.data_size` | Yes | Yes | `General.DataSize` |
| Footer Size | `general.footer_size` | Yes | Yes | `General.FooterSize` |
| Is Streamable | `general.is_streamable` | Yes | Yes | `General.IsStreamable` |
| Title | `general.title` | Yes | Yes | `General.Title` |
| Encoded Date | `general.encoded_date` | Yes | Yes | `General.Encoded_Date` |
| Tagged Date | `general.tagged_date` | Yes | Yes | `General.Tagged_Date` |
| Encoded Application | `general.encoded_application` | Yes | Yes | `General.Encoded_Application` |
| Encoded Application Name | `general.encoded_application_name` | Yes | Yes | `General.Encoded_Application_Name` |
| Encoded Application Version | `general.encoded_application_version` | Yes | Yes | `General.Encoded_Application_Version` |
| Encoded Library | `general.encoded_library` | Yes | Yes | `General.Encoded_Library` |
| Encoded Library Name | `general.encoded_library_name` | Yes | Yes | `General.Encoded_Library_Name` |
| Extra (JSON) | `general.extra` | Yes | Text search | Each key, by its name |
| Misc (JSON) | `general.misc` | Yes | Text search | Each key, by its name |
| Unique ID | None | No, stored only | No | `General.UniqueID` |

### Misc on General

In a measured library of 140,000 files, the 130,000 General tracks held 43 different Misc keys. The 32 on at least 10 tracks are listed.

| Key | Tracks |
|---|---|
| `ThanksTo` | 22,000 |
| `Comment` | 11,000 |
| `Copyright` | 10,000 |
| `Compilation` | 4,700 |
| `Lyrics` | 4,500 |
| `Movie` | 3,800 |
| `EncodedBy` | 2,000 |
| `Description` | 1,500 |
| `BPM` | 1,200 |
| `Released_Date` | 1,100 |
| `Album_ReplayGain_Gain` | 880 |
| `Album_ReplayGain_Peak` | 880 |
| `Grouping` | 850 |
| `Cover` | 630 |
| `Cover_Description` | 630 |
| `Cover_Type` | 630 |
| `Album_Sort` | 290 |
| `Track_Sort` | 200 |
| `Rating` | 110 |
| `OriginalSourceForm` | 98 |
| `Title_More` | 71 |
| `Track_More` | 71 |
| `Recorded_Date` | 60 |
| `Encoded_Library_Version` | 45 |
| `Original_Performer` | 35 |
| `ContentType` | 26 |
| `Service_Url` | 17 |
| `OverallBitRate_Maximum` | 16 |
| `Encoded_Library_Settings` | 14 |
| `Original_Lyricist` | 13 |
| `ServiceName` | 12 |
| `Owner` | 10 |

### Extra on General

The General Extra document holds the file's own tags, such as an encoder's note or a music file's credits, 1,300 different names in the measured library. The music tags among them also fill the *Music Tags* source.

## Video

Each video track, one row per track.

| Field | Key | Column | *Media Table* filter | Task condition |
|---|---|---|---|---|
| Stream Order | `video.stream_order` | Yes | Yes | `Video.StreamOrder` |
| Stream Kind Order | `video.stream_kind_order` | Yes | Yes | No |
| Track ID | `video.track_id` | Yes | Yes | `Video.ID` |
| Format | `video.format` | Yes | Yes | `Video.Format` |
| Format Profile | `video.format_profile` | Yes | Yes | `Video.Format_Profile` |
| Format Level | `video.format_level` | Yes | Yes | `Video.Format_Level` |
| Format Tier | `video.format_tier` | Yes | Yes | `Video.Format_Tier` |
| HDR Format | `video.hdr_format` | Yes | Yes | `Video.HDR_Format` |
| HDR Format Compatibility | `video.hdr_format_compatibility` | Yes | Yes | `Video.HDR_Format_Compatibility` |
| HDR Format Profile | `video.hdr_format_profile` | Yes | Yes | `Video.HDR_Format_Profile` |
| HDR Format Version | `video.hdr_format_version` | Yes | Yes | `Video.HDR_Format_Version` |
| HDR Format Level | `video.hdr_format_level` | Yes | Yes | `Video.HDR_Format_Level` |
| HDR Format Settings | `video.hdr_format_settings` | Yes | Yes | `Video.HDR_Format_Settings` |
| Format Settings Cabac | `video.format_settings_cabac` | Yes | Yes | `Video.Format_Settings_CABAC` |
| Format Settings Ref Frames | `video.format_settings_ref_frames` | Yes | Yes | `Video.Format_Settings_RefFrames` |
| Format Settings Slice Count | `video.format_settings_slice_count` | Yes | Yes | `Video.Format_Settings_SliceCount` |
| Format Settings GOP | `video.format_settings_gop` | Yes | Yes | `Video.Format_Settings_GOP` |
| Codec ID | `video.codec_id` | Yes | Yes | `Video.CodecID` |
| Duration | `video.duration` | Yes | Yes | `Video.Duration` |
| Bit Rate Mode | `video.bit_rate_mode` | Yes | Yes | `Video.BitRate_Mode` |
| Bit Rate | `video.bit_rate` | Yes | Yes | `Video.BitRate` |
| Bit Rate Nominal | `video.bit_rate_nominal` | Yes | Yes | `Video.BitRate_Nominal` |
| Bit Rate Maximum | `video.bit_rate_maximum` | Yes | Yes | `Video.BitRate_Maximum` |
| Buffer Size | `video.buffer_size` | Yes | Yes | `Video.BufferSize` |
| Resolution | `video.resolution` | Yes | Yes | No |
| Width | `video.width` | Yes | Yes | `Video.Width` |
| Height | `video.height` | Yes | Yes | `Video.Height` |
| Sampled Width | `video.sampled_width` | Yes | Yes | `Video.Sampled_Width` |
| Sampled Height | `video.sampled_height` | Yes | Yes | `Video.Sampled_Height` |
| Stored Width | `video.stored_width` | Yes | Yes | `Video.Stored_Width` |
| Stored Height | `video.stored_height` | Yes | Yes | `Video.Stored_Height` |
| Pixel Aspect Ratio | `video.pixel_aspect_ratio` | Yes | Yes | `Video.PixelAspectRatio` |
| Display Aspect Ratio | `video.display_aspect_ratio` | Yes | Yes | `Video.DisplayAspectRatio` |
| Rotation | `video.rotation` | Yes | Yes | `Video.Rotation` |
| Frame Rate Mode | `video.frame_rate_mode` | Yes | Yes | `Video.FrameRate_Mode` |
| Frame Rate Mode Original | `video.frame_rate_mode_original` | Yes | Yes | `Video.FrameRate_Mode_Original` |
| Frame Rate | `video.frame_rate` | Yes | Yes | `Video.FrameRate` |
| Frame Rate Original | `video.frame_rate_original` | Yes | Yes | `Video.FrameRate_Original` |
| Frame Rate Num | `video.frame_rate_num` | Yes | Yes | `Video.FrameRate_Num` |
| Frame Rate Den | `video.frame_rate_den` | Yes | Yes | `Video.FrameRate_Den` |
| Frame Count | `video.frame_count` | Yes | Yes | `Video.FrameCount` |
| Color Space | `video.color_space` | Yes | Yes | `Video.ColorSpace` |
| Chroma Subsampling | `video.chroma_subsampling` | Yes | Yes | `Video.ChromaSubsampling` |
| Chroma Subsampling Position | `video.chroma_subsampling_position` | Yes | Yes | `Video.ChromaSubsampling_Position` |
| Bit Depth | `video.bit_depth` | Yes | Yes | `Video.BitDepth` |
| Compression Mode | `video.compression_mode` | Yes | Yes | `Video.Compression_Mode` |
| Scan Type | `video.scan_type` | Yes | Yes | `Video.ScanType` |
| Delay | `video.delay` | Yes | Yes | `Video.Delay` |
| Delay Source | `video.delay_source` | Yes | Yes | `Video.Delay_Source` |
| Stream Size | `video.stream_size` | Yes | Yes | `Video.StreamSize` |
| Title | `video.title` | Yes | Yes | `Video.Title` |
| Encoded Library | `video.encoded_library` | Yes | Yes | `Video.Encoded_Library` |
| Encoded Library Name | `video.encoded_library_name` | Yes | Yes | `Video.Encoded_Library_Name` |
| Encoded Library Version | `video.encoded_library_version` | Yes | Yes | `Video.Encoded_Library_Version` |
| Encoded Library Settings | `video.encoded_library_settings` | Yes | Yes | `Video.Encoded_Library_Settings` |
| Language | `video.language` | Yes | Yes | `Video.Language` |
| Language Normalized | `video.language_normalized` | Yes | Yes | No |
| Encoded Date | `video.encoded_date` | Yes | Yes | `Video.Encoded_Date` |
| Tagged Date | `video.tagged_date` | Yes | Yes | `Video.Tagged_Date` |
| Default | `video.default` | Yes | Yes | `Video.Default` |
| Forced | `video.forced` | Yes | Yes | `Video.Forced` |
| Colour Range | `video.colour_range` | Yes | Yes | `Video.colour_range` |
| Colour Range Source | `video.colour_range_source` | Yes | Yes | `Video.colour_range_Source` |
| Colour Description Present | `video.colour_description_present` | Yes | Yes | `Video.colour_description_present` |
| Colour Description Present Source | `video.colour_description_present_source` | Yes | Yes | `Video.colour_description_present_Source` |
| Colour Primaries | `video.colour_primaries` | Yes | Yes | `Video.colour_primaries` |
| Colour Primaries Source | `video.colour_primaries_source` | Yes | Yes | `Video.colour_primaries_Source` |
| Transfer Characteristics | `video.transfer_characteristics` | Yes | Yes | `Video.transfer_characteristics` |
| Transfer Characteristics Source | `video.transfer_characteristics_source` | Yes | Yes | `Video.transfer_characteristics_Source` |
| Matrix Coefficients | `video.matrix_coefficients` | Yes | Yes | `Video.matrix_coefficients` |
| Matrix Coefficients Source | `video.matrix_coefficients_source` | Yes | Yes | `Video.matrix_coefficients_Source` |
| Extra (JSON) | `video.extra` | Yes | Text search | Each key, by its name |
| Misc (JSON) | `video.misc` | Yes | Text search | Each key, by its name |
| Unique ID | None | No, stored only | No | `Video.UniqueID` |

### Misc on Video

In a measured library of 140,000 files, the 74,000 video tracks held 41 different Misc keys. The 17 on at least 10 tracks are listed.

| Key | Tracks |
|---|---|
| `Standard` | 730 |
| `DisplayAspectRatio_Original` | 250 |
| `ScanOrder` | 180 |
| `PixelAspectRatio_Original` | 90 |
| `MasteringDisplay_ColorPrimaries` | 87 |
| `MasteringDisplay_ColorPrimaries_Source` | 87 |
| `MasteringDisplay_Luminance` | 87 |
| `MasteringDisplay_Luminance_Max` | 87 |
| `MasteringDisplay_Luminance_Min` | 87 |
| `MasteringDisplay_Luminance_Source` | 87 |
| `MaxCLL` | 84 |
| `MaxCLL_Source` | 84 |
| `MaxFALL` | 84 |
| `MaxFALL_Source` | 84 |
| `OriginalSourceMedium_ID` | 58 |
| `HDR_Format_Compression` | 26 |
| `TimeCode_FirstFrame` | 12 |

### Extra on Video

In a measured library of 140,000 files, the 74,000 video tracks held 39 different Extra keys. The 10 on at least 10 tracks are listed.

| Key | Tracks |
|---|---|
| `VENDOR_ID` | 3,100 |
| `OriginalSourceMedium` | 58 |
| `ENCODERPARAMETERS` | 57 |
| `ENCODERTYPE` | 57 |
| `VARIANT_BITRATE` | 45 |
| `FILENAME` | 43 |
| `MIMETYPE` | 43 |
| `SOURCE` | 26 |
| `Writing_application` | 19 |
| `Writing_library` | 19 |

## Audio

Each audio track, one row per track.

| Field | Key | Column | *Media Table* filter | Task condition |
|---|---|---|---|---|
| Stream Order | `audio.stream_order` | Yes | Yes | `Audio.StreamOrder` |
| Stream Kind Order | `audio.stream_kind_order` | Yes | Yes | No |
| Track ID | `audio.track_id` | Yes | Yes | `Audio.ID` |
| Unique ID | `audio.unique_id` | Yes | Yes | `Audio.UniqueID` |
| Format | `audio.format` | Yes | Yes | `Audio.Format` |
| Format Version | `audio.format_version` | Yes | Yes | `Audio.Format_Version` |
| Format Profile | `audio.format_profile` | Yes | Yes | `Audio.Format_Profile` |
| Format Settings Mode | `audio.format_settings_mode` | Yes | Yes | `Audio.Format_Settings_Mode` |
| Format Settings Sbr | `audio.format_settings_sbr` | Yes | Yes | `Audio.Format_Settings_SBR` |
| Format Commercial If Any | `audio.format_commercial_if_any` | Yes | Yes | `Audio.Format_Commercial_IfAny` |
| Format Settings Endianness | `audio.format_settings_endianness` | Yes | Yes | `Audio.Format_Settings_Endianness` |
| Format Additional Features | `audio.format_additional_features` | Yes | Yes | `Audio.Format_AdditionalFeatures` |
| Codec ID | `audio.codec_id` | Yes | Yes | `Audio.CodecID` |
| Duration | `audio.duration` | Yes | Yes | `Audio.Duration` |
| Bit Rate Mode | `audio.bit_rate_mode` | Yes | Yes | `Audio.BitRate_Mode` |
| Bit Rate | `audio.bit_rate` | Yes | Yes | `Audio.BitRate` |
| Bit Rate Nominal | `audio.bit_rate_nominal` | Yes | Yes | `Audio.BitRate_Nominal` |
| Bit Rate Maximum | `audio.bit_rate_maximum` | Yes | Yes | `Audio.BitRate_Maximum` |
| Bit Rate Minimum | `audio.bit_rate_minimum` | Yes | Yes | `Audio.BitRate_Minimum` |
| Channels | `audio.channels` | Yes | Yes | `Audio.Channels` |
| Channel Positions | `audio.channel_positions` | Yes | Yes | `Audio.ChannelPositions` |
| Channel Layout | `audio.channel_layout` | Yes | Yes | `Audio.ChannelLayout` |
| Samples Per Frame | `audio.samples_per_frame` | Yes | Yes | `Audio.SamplesPerFrame` |
| Sampling Rate | `audio.sampling_rate` | Yes | Yes | `Audio.SamplingRate` |
| Sampling Count | `audio.sampling_count` | Yes | Yes | `Audio.SamplingCount` |
| Frame Rate | `audio.frame_rate` | Yes | Yes | `Audio.FrameRate` |
| Frame Count | `audio.frame_count` | Yes | Yes | `Audio.FrameCount` |
| Bit Depth | `audio.bit_depth` | Yes | Yes | `Audio.BitDepth` |
| Compression Mode | `audio.compression_mode` | Yes | Yes | `Audio.Compression_Mode` |
| Delay | `audio.delay` | Yes | Yes | `Audio.Delay` |
| Delay Source | `audio.delay_source` | Yes | Yes | `Audio.Delay_Source` |
| Video Delay | `audio.video_delay` | Yes | Yes | `Audio.Video_Delay` |
| Stream Size | `audio.stream_size` | Yes | Yes | `Audio.StreamSize` |
| Title | `audio.title` | Yes | Yes | `Audio.Title` |
| Encoded Library | `audio.encoded_library` | Yes | Yes | `Audio.Encoded_Library` |
| Encoded Library Settings | `audio.encoded_library_settings` | Yes | Yes | `Audio.Encoded_Library_Settings` |
| Language | `audio.language` | Yes | Yes | `Audio.Language` |
| Language Normalized | `audio.language_normalized` | Yes | Yes | No |
| Service Kind | `audio.service_kind` | Yes | Yes | `Audio.ServiceKind` |
| Encoded Date | `audio.encoded_date` | Yes | Yes | `Audio.Encoded_Date` |
| Tagged Date | `audio.tagged_date` | Yes | Yes | `Audio.Tagged_Date` |
| Default | `audio.default` | Yes | Yes | `Audio.Default` |
| Forced | `audio.forced` | Yes | Yes | `Audio.Forced` |
| Has Replay Gain | `audio.has_replay_gain` | Yes | Yes | No |
| Extra (JSON) | `audio.extra` | Yes | Text search | Each key, by its name |
| Misc (JSON) | `audio.misc` | Yes | Text search | Each key, by its name |

### Misc on Audio

In a measured library of 140,000 files, the 140,000 audio tracks held 26 different Misc keys. The 16 on at least 10 tracks are listed.

| Key | Tracks |
|---|---|
| `Format_Settings_ModeExtension` | 18,000 |
| `ReplayGain_Peak` | 1,300 |
| `Format_Settings_PS` | 430 |
| `Encoded_Library_Name` | 420 |
| `Encoded_Library_Date` | 420 |
| `Encoded_Library_Version` | 420 |
| `Format_Settings_Floor` | 310 |
| `FrameRate_Den` | 190 |
| `FrameRate_Num` | 190 |
| `OriginalSourceMedium_ID` | 180 |
| `Channels_Original` | 79 |
| `ChannelLayout_Original` | 77 |
| `ChannelPositions_Original` | 77 |
| `BitDepth_Detected` | 73 |
| `Encoded_Application` | 19 |
| `Duration_LastFrame` | 13 |

### Extra on Audio

In a measured library of 140,000 files, the 140,000 audio tracks held 56 different Extra keys. The 42 on at least 10 tracks are listed.

| Key | Tracks |
|---|---|
| `acmod` | 32,000 |
| `bsid` | 32,000 |
| `dialnorm` | 32,000 |
| `dialnorm_Average` | 32,000 |
| `dialnorm_Minimum` | 32,000 |
| `lfeon` | 32,000 |
| `compr` | 28,000 |
| `compr_Average` | 26,000 |
| `compr_Count` | 26,000 |
| `compr_Maximum` | 26,000 |
| `compr_Minimum` | 26,000 |
| `dsurmod` | 15,000 |
| `lorocmixlev` | 6,200 |
| `lorosurmixlev` | 6,200 |
| `ltrtcmixlev` | 6,200 |
| `ltrtsurmixlev` | 6,200 |
| `mixlevel` | 5,500 |
| `dynrng_Average` | 5,000 |
| `dynrng_Count` | 5,000 |
| `dynrng_Maximum` | 5,000 |
| `dynrng_Minimum` | 5,000 |
| `cmixlev` | 4,200 |
| `surmixlev` | 4,200 |
| `roomtyp` | 3,800 |
| `VENDOR_ID` | 3,000 |
| `dmixmod` | 2,400 |
| `dynrng` | 2,000 |
| `BedChannelConfiguration` | 840 |
| `BedChannelCount` | 840 |
| `NumberOfDynamicObjects` | 840 |
| `ComplexityIndex` | 790 |
| `MD5_Unencoded` | 720 |
| `ENCODER_OPTIONS` | 460 |
| `OriginalSourceMedium` | 180 |
| `MP3Gain__Min_Max` | 92 |
| `MP3Gain__Undo` | 79 |
| `Comment` | 75 |
| `Track_Position` | 74 |
| `ENCODED_USING` | 70 |
| `SOURCE` | 42 |
| `VARIANT_BITRATE` | 35 |
| `ID3V2_PRIV_COM_APPLE_STREAMING_TRANSPORTSTREAMTIMESTAMP` | 10 |

## Subtitle

Each subtitle track, one row per track. A task condition names these tracks `Text`, as MediaInfo does.

| Field | Key | Column | *Media Table* filter | Task condition |
|---|---|---|---|---|
| Stream Order | `text.stream_order` | Yes | Yes | `Text.StreamOrder` |
| Stream Kind Order | `text.stream_kind_order` | Yes | Yes | No |
| Track ID | `text.track_id` | Yes | Yes | `Text.ID` |
| Unique ID | `text.unique_id` | Yes | Yes | `Text.UniqueID` |
| Format | `text.format` | Yes | Yes | `Text.Format` |
| Codec ID | `text.codec_id` | Yes | Yes | `Text.CodecID` |
| Duration | `text.duration` | Yes | Yes | `Text.Duration` |
| Bit Rate | `text.bit_rate` | Yes | Yes | `Text.BitRate` |
| Frame Rate | `text.frame_rate` | Yes | Yes | `Text.FrameRate` |
| Frame Count | `text.frame_count` | Yes | Yes | `Text.FrameCount` |
| Element Count | `text.element_count` | Yes | Yes | `Text.ElementCount` |
| Compression Mode | `text.compression_mode` | Yes | Yes | `Text.Compression_Mode` |
| Stream Size | `text.stream_size` | Yes | Yes | `Text.StreamSize` |
| Title | `text.title` | Yes | Yes | `Text.Title` |
| Language | `text.language` | Yes | Yes | `Text.Language` |
| Language Normalized | `text.language_normalized` | Yes | Yes | No |
| Service Kind | `text.service_kind` | Yes | Yes | `Text.ServiceKind` |
| Default | `text.default` | Yes | Yes | `Text.Default` |
| Forced | `text.forced` | Yes | Yes | `Text.Forced` |
| Extra (JSON) | `text.extra` | Yes | Text search | Each key, by its name |
| Misc (JSON) | `text.misc` | Yes | Text search | Each key, by its name |

### Misc on Subtitle

In a measured library of 140,000 files, the 91,000 subtitle tracks held 23 different Misc keys. The 3 on at least 10 tracks are listed.

| Key | Tracks |
|---|---|
| `MuxingMode` | 3,700 |
| `Encoded_Library` | 870 |
| `OriginalSourceMedium_ID` | 140 |

### Extra on Subtitle

In a measured library of 140,000 files, the 91,000 subtitle tracks held 7 different Extra keys. The 2 on at least 10 tracks are listed.

| Key | Tracks |
|---|---|
| `OriginalSourceMedium` | 140 |
| `SOURCE` | 73 |
