<?php

declare(strict_types=1);

namespace App\MediaInfo\Parsing;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\MediaInfoDerivation;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoRecordBuilder;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;

/**
 * Turns `ffprobe -print_format json` output into the same {@see MediaInfoRecord} the
 * mediainfo parser produces.
 *
 * It exists for the files mediainfo answers about but cannot read. On the reference library
 * that is 365 rows: 319 MP3s whose ID3v2 tags run to 17.8 MB, which mediainfo will not
 * parse past, reproduced on MediaInfoLib v23.11, v25.04 and v26.01, plus one MKV. ffprobe
 * reads all of them correctly. docs/APP_COMPONENTS.md "The ffprobe fallback" is the design.
 *
 * A partial but true row beats an empty one, and a fabricated row beats neither.
 *
 * ffprobe cannot fill the schema. Fourteen `mediainfo_video_tracks` and `mediainfo_audio_tracks` columns
 * between 97% and 100% filled have no ffprobe source: the whole `encoded_library*` family,
 * which mediainfo reads out of the x265 settings blob in SEI and VUI, `format_tier`,
 * `frame_rate_mode`, the Matroska `codec_id` and per-track `unique_id`,
 * `channel_positions`, `samples_per_frame`, and mediainfo's `*_Source` columns, which are a
 * mediainfo concept rather than a fact about the file. Each is left NULL here. Nothing is
 * guessed, and no value is invented to make a row look complete.
 *
 * What it derives, it derives from something real: a level integer divided by its codec's
 * documented convention, a lossless or lossy verdict from the codec name, an aspect ratio
 * converted from `16:9` to `1.778`. Where ffprobe and mediainfo use different words for the
 * same thing, {@see FfprobeVocabulary} translates.
 *
 * Two traps produce plausible-looking wrong data. A JPEG is not a video: ffprobe reports
 * still images and embedded cover art as `codec_type: "video"`, so a naive mapping gives
 * every recovered MP3 a phantom video track and costs the artwork rows the `image_count`
 * that keeps them from being re-probed forever; see {@see classifyStream()}. And `track` is
 * a position rather than a title: ffprobe's `track` tag is `"2/13"` where mediainfo's
 * `Track` field is the track name, which is why {@see MusicTagNormalizer} lists `track` as
 * a source for `track_title`; see {@see musicTags()}.
 */
final class FfprobeJsonParser
{
    /**
     * ID3 frame IDs ffmpeg passes through untranslated, mapped to the mediainfo or Picard
     * tag name {@see MusicTagNormalizer} understands. That name is lower-cased there, so
     * the case here is for readability.
     *
     * ffmpeg maps the ID3 frames it has a canonical name for, such as `TIT2` to `title` and
     * `TPE1` to `artist`, and emits the rest as the raw four-character frame ID. mediainfo
     * cooks all of them, so without this table these columns go NULL on an ffprobe-sourced
     * row while the data is present. Their fill rates in this library are `isrc` 67%,
     * `original_released_date` 94%, `media` 93%, `album_performer_sort` 94% and
     * `lyricist` 23%.
     *
     * @var array<string, string>
     */
    private const array ID3_FRAME_ALIASES = [
        'TSRC' => 'ISRC',                   // → isrc
        'TDOR' => 'originaldate',           // → original_released_date / original_year
        'TDRC' => 'date',                   // → recorded_date
        'TMED' => 'media',                  // → media
        'TSO2' => 'albumartistsort',        // → album_performer_sort
        'TSOP' => 'artistsort',             // → performer_sort
        'TSOC' => 'composersort',           // → composer_sort
        'TEXT' => 'lyricist',               // → lyricist
        'TPUB' => 'publisher',              // → label
        'TLAN' => 'language',
        'TCOP' => 'copyright',
    ];

    /**
     * Tag keys renamed before indexing because their ffprobe spelling means something
     * else to {@see MusicTagNormalizer}, or nothing at all.
     *
     * `track` is the one that matters. ffprobe emits the ID3 TRCK frame as
     * `"track": "2/13"`, which is a position. mediainfo's General track has a `Track` field
     * holding the track name, so `MusicTagNormalizer::SINGLE_FIELDS['track_title']` lists
     * `'track'` as a source. Passed through unrenamed, a file with no `title` tag gets
     * `"1/6"` written into `track_title`, a wrong value that looks like a real one. Renaming
     * to `tracknumber` puts it where the normalizer's `position()` logic handles the
     * combined `"N/M"` form.
     *
     * @var array<string, string>
     */
    private const array POSITION_TAG_RENAMES = [
        'track' => 'tracknumber',
        'disc'  => 'discnumber',
    ];

    /**
     * Tag keys consumed into `mediainfo_general_tracks` columns.
     *
     * Listed so {@see musicTags()} does not offer them to the music normalizer as track
     * tags. They stay in `extra` verbatim, as mediainfo keeps its own mapped fields there.
     *
     * @var list<string>
     */
    private const array GENERAL_ONLY_TAGS = ['encoder', 'creation_time'];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly LanguageUtils $languageUtils,
        private readonly MusicTagNormalizer $musicTagNormalizer,
    ) {}

    /**
     * @param array<string, mixed> $json Decoded ffprobe output.
     */
    public function parse(array $json, int $mediaFileId, int $sourceMtime, int $sourceSize): MediaInfoRecord
    {
        $format = Cast::toStringKeyedArray($json['format'] ?? null, dropEmptyKeys: true);
        $streams = is_array($json['streams'] ?? null) ? array_values($json['streams']) : [];
        $chapters = is_array($json['chapters'] ?? null) ? $json['chapters'] : [];
        $formatName = Cast::toString($format['format_name'] ?? '');
        $version = $this->proberVersion($json);

        $builder = new MediaInfoRecordBuilder();

        // A file ffprobe refused produces well-formed JSON with no `format` object. There is
        // nothing to describe and nothing to store, and the caller recognizes the resulting
        // empty record and marks the file unreadable.
        if ($format === []) {
            $this->logger->debug('No format section for media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));

            return $builder->build();
        }

        if ($formatName !== '' && !FfprobeVocabulary::isKnownContainer($formatName)
            && !FfprobeVocabulary::isStillImageContainer($formatName)) {
            // Not a failure: the raw name is stored as it stands, which is true. Logged so a
            // gap in the vocabulary table shows up rather than splitting a filter.
            $this->logger->verbose(sprintf(
                'No mediainfo spelling known for container "%s" (media_file_id=%d); storing verbatim.',
                LogText::name($formatName),
                $mediaFileId,
            ), LogCategory::forClass(self::class));
        }

        $counts = ['Video' => 0, 'Audio' => 0, 'Text' => 0, 'Image' => 0, 'Other' => 0];
        // A still-image container's mediainfo Format is the picture's codec, such as JPEG or
        // PNG, rather than the `*_pipe` demuxer's name. Captured on the way past rather than
        // by a second walk from parseGeneral().
        $firstVideoFormat = null;
        /** @var array<string, mixed> $coverTags */
        $coverTags = [];
        foreach ($streams as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            /** @var array<string, mixed> $stream */
            $kind = $this->classifyStream($stream, $formatName);
            if ($kind === null) {
                // mediainfo counts a data stream, such as a timecode track, as an Other track.
                $counts['Other'] += Cast::toString($stream['codec_type'] ?? '') === 'data' ? 1 : 0;
                continue;
            }

            $codecName = Cast::toString($stream['codec_name'] ?? '');
            if ($firstVideoFormat === null && $codecName !== '' && ($kind === 'Video' || $kind === 'Image')) {
                $firstVideoFormat = FfprobeVocabulary::videoFormat($codecName);
            }
            if ($kind === 'Image' && $coverTags === []) {
                $coverTags = $this->coverTags($stream, $codecName);
            }

            match ($kind) {
                'Video' => $builder->addVideoTrack($this->parseVideo($stream, $mediaFileId, $counts['Video'])),
                'Audio' => $builder->addAudioTrack($this->parseAudio($stream, $mediaFileId, $counts['Audio'])),
                'Text'  => $builder->addTextTrack($this->parseText($stream, $mediaFileId, $counts['Text'], $formatName)),
                // Images get no track table of their own, and mediainfo has none either.
                // They exist here to be counted, which keeps artwork out of the unusable-row
                // predicate.
                'Image' => null,
            };
            $counts[$kind]++;
        }

        $tags = $this->normalizeTagKeys(Cast::toStringKeyedArray($format['tags'] ?? null, dropEmptyKeys: true));
        $music = $this->musicTagNormalizer->normalize(
            [],
            [...$this->musicTags($tags), ...$coverTags],
            $mediaFileId,
        );
        $builder->setMusic($music);
        $builder->setGeneral($this->parseGeneral(
            $format,
            $formatName,
            $tags,
            $counts,
            count($chapters),
            $firstVideoFormat,
            $mediaFileId,
            $sourceMtime,
            $sourceSize,
            $version,
        ));

        $this->logger->verbose(sprintf(
            'Parsed media_file_id=%d via %s: video=%d audio=%s text=%s image=%s music=%s',
            $mediaFileId,
            $version ?? 'ffprobe',
            $counts['Video'],
            CountFormatter::format($counts['Audio']),
            CountFormatter::format($counts['Text']),
            CountFormatter::format($counts['Image']),
            $music !== null ? 'yes' : 'no',
        ), LogCategory::forClass(self::class));
        return MediaInfoDerivation::derive($builder->build());
    }

    /**
     * Which mediainfo track kind a stream is, or null for one we do not store.
     *
     * The image branch is why this is a method rather than a read of `codec_type`. ffprobe
     * has no image concept: a JPEG file, a PNG and the cover art inside an MP3 are all
     * `codec_type: "video"`, indistinguishable at that level from a feature film. mediainfo
     * calls them Image tracks and counts them in `image_count`.
     *
     * `image_count` is the clause that keeps
     * {@see \App\MediaInfo\Database\MediaInfoRepository::UNUSABLE_MEDIAINFO_ROW} from
     * classifying 20,000 legitimately duration-less artwork rows as failed probes, so an
     * ffprobe row that filed its JPEG as video hands those files back to the re-probe queue
     * on every scan and invents a video track for every music file with a cover.
     *
     * Two signals, because there are two cases. Embedded artwork announces itself with
     * `disposition.attached_pic`, and a standalone image is identified by its container,
     * which ffmpeg demuxes through `<codec>_pipe`.
     *
     * @param array<string, mixed> $stream
     * @return 'Video'|'Audio'|'Text'|'Image'|null
     */
    private function classifyStream(array $stream, string $formatName): ?string
    {
        $codecType = Cast::toString($stream['codec_type'] ?? '');

        if ($codecType === 'audio') {
            return 'Audio';
        }
        if ($codecType === 'subtitle') {
            return 'Text';
        }
        if ($codecType !== 'video') {
            // `data` and `attachment` streams, such as timecode tracks and the fonts in an anime
            // MKV, have no track table. {@see parse()} counts the data streams.
            return null;
        }

        $disposition = Cast::toStringKeyedArray($stream['disposition'] ?? null, dropEmptyKeys: true);
        if (Cast::toInt($disposition['attached_pic'] ?? 0) === 1) {
            return 'Image';
        }

        return FfprobeVocabulary::isStillImageContainer($formatName) ? 'Image' : 'Video';
    }

    /**
     * @param array<string, mixed> $format
     * @param array<string, mixed> $tags Already key-normalized.
     * @param array{Video:int, Audio:int, Text:int, Image:int, Other:int} $counts
     */
    private function parseGeneral(
        array $format,
        string $formatName,
        array $tags,
        array $counts,
        int $chapterCount,
        ?string $firstVideoFormat,
        int $mediaFileId,
        int $sourceMtime,
        int $sourceSize,
        ?string $version,
    ): MediaInfoGeneral {
        $generalFormat = FfprobeVocabulary::isStillImageContainer($formatName)
            ? $firstVideoFormat ?? FfprobeVocabulary::container($formatName)
            : FfprobeVocabulary::container($formatName);

        return new MediaInfoGeneral(
            mediaFileId       : $mediaFileId,
            sourceMtime       : $sourceMtime,
            sourceSize        : $sourceSize,
            mediainfoVersion  : $version,
            videoCount        : $counts['Video'],
            audioCount        : $counts['Audio'],
            textCount         : $counts['Text'],
            imageCount        : $counts['Image'],
            menuCount         : $chapterCount,
            otherCount        : $counts['Other'],
            fileExtension     : $this->fileExtension($format),
            format            : $generalFormat !== '' ? $generalFormat : null,
            fileSize          : Cast::toIntOrNull($format['size'] ?? null),
            duration          : Cast::toFloatOrNull($format['duration'] ?? null),
            overallBitRate    : Cast::toIntOrNull($format['bit_rate'] ?? null),
            title             : $this->nonEmpty($tags['title'] ?? null),
            // ffprobe's container-level `encoder` tag is what mediainfo files under
            // Encoded_Library, which for Matroska is the libebml and libmatroska pair. The
            // muxing application, such as mkvmerge, is not exposed, so encoded_application*
            // stay NULL rather than borrowing this value.
            encodedDate       : $this->nonEmpty($tags['creation_time'] ?? null),
            encodedLibrary    : $this->nonEmpty($tags['encoder'] ?? null),
            extra             : $this->stripFingerprints($tags),
            // `misc` is mediainfo's popularity radar for fields awaiting routing; see
            // MediaInfoJsonParser section 1.1. Filling it with ffprobe-shaped keys would
            // corrupt those counts, so an ffprobe row contributes nothing to it, which also
            // leaves it free to carry the marker for a file no prober could read.
            misc              : [],
        );
    }

    /**
     * @param array<string, mixed> $stream
     */
    private function parseVideo(array $stream, int $mediaFileId, int $streamKindOrder): MediaInfoVideo
    {
        $codecName = Cast::toString($stream['codec_name'] ?? '');
        $tags = $this->normalizeTagKeys(Cast::toStringKeyedArray($stream['tags'] ?? null, dropEmptyKeys: true));
        $disposition = Cast::toStringKeyedArray($stream['disposition'] ?? null, dropEmptyKeys: true);
        [$language, $normalized] = $this->parseLanguage($tags['language'] ?? null);
        [$frameRate, $num, $den] = $this->frameRate($stream);

        return new MediaInfoVideo(
            mediaFileId       : $mediaFileId,
            streamOrder       : Cast::toIntOrNull($stream['index'] ?? null),
            streamKindOrder   : $streamKindOrder,
            format            : $codecName !== '' ? FfprobeVocabulary::videoFormat($codecName) : null,
            formatProfile     : $this->nonEmpty($stream['profile'] ?? null),
            formatLevel       : FfprobeVocabulary::formatLevel($codecName, Cast::toIntOrNull($stream['level'] ?? null)),
            duration          : $this->streamDuration($stream, $tags),
            // Only from the Matroska statistics tags. Absent on an untagged container, and
            // left NULL there rather than computed from a guess at overhead.
            bitRate           : Cast::toIntOrNull($tags['BPS'] ?? null),
            width             : Cast::toIntOrNull($stream['width'] ?? null),
            height            : Cast::toIntOrNull($stream['height'] ?? null),
            sampledWidth      : Cast::toIntOrNull($stream['coded_width'] ?? null),
            sampledHeight     : Cast::toIntOrNull($stream['coded_height'] ?? null),
            pixelAspectRatio  : $this->ratioToDecimal($stream['sample_aspect_ratio'] ?? null),
            displayAspectRatio: $this->ratioToDecimal($stream['display_aspect_ratio'] ?? null),
            frameRate         : $frameRate,
            frameRateNum      : $num,
            frameRateDen      : $den,
            frameCount        : Cast::toIntOrNull($tags['NUMBER_OF_FRAMES'] ?? null),
            // pix_fmt rather than bits_per_raw_sample, because ffprobe omits the latter for
            // HEVC in Matroska, which is most of this library's video.
            bitDepth          : Cast::toIntOrNull($stream['bits_per_raw_sample'] ?? null)
                ?? FfprobeVocabulary::bitDepth($this->nonEmpty($stream['pix_fmt'] ?? null)),
            delay             : Cast::toFloatOrNull($stream['start_time'] ?? null),
            streamSize        : Cast::toIntOrNull($tags['NUMBER_OF_BYTES'] ?? null),
            title             : $this->nonEmpty($tags['title'] ?? null),
            language          : $language,
            languageNormalized: $normalized,
            default           : $this->flag($disposition, 'default'),
            forced            : $this->flag($disposition, 'forced'),
            colourRange       : $this->nonEmpty($stream['color_range'] ?? null),
            colourPrimaries   : $this->nonEmpty($stream['color_primaries'] ?? null),
            transferCharacteristics: $this->nonEmpty($stream['color_transfer'] ?? null),
            matrixCoefficients: $this->nonEmpty($stream['color_space'] ?? null),
        );
    }

    /**
     * @param array<string, mixed> $stream
     */
    private function parseAudio(array $stream, int $mediaFileId, int $streamKindOrder): MediaInfoAudio
    {
        $codecName = Cast::toString($stream['codec_name'] ?? '');
        $tags = $this->normalizeTagKeys(Cast::toStringKeyedArray($stream['tags'] ?? null, dropEmptyKeys: true));
        $disposition = Cast::toStringKeyedArray($stream['disposition'] ?? null, dropEmptyKeys: true);
        [$language, $normalized] = $this->parseLanguage($tags['language'] ?? null);
        $duration = $this->streamDuration($stream, $tags);
        $samplingRate = Cast::toIntOrNull($stream['sample_rate'] ?? null);

        return new MediaInfoAudio(
            mediaFileId       : $mediaFileId,
            streamOrder       : Cast::toIntOrNull($stream['index'] ?? null),
            streamKindOrder   : $streamKindOrder,
            format            : $codecName !== '' ? FfprobeVocabulary::audioFormat($codecName) : null,
            // ffprobe's `profile` is mediainfo's Format_AdditionalFeatures for AAC, such as
            // "LC" and "HE-AAC", which is where the library's 33.8% filled column comes from.
            formatAdditionalFeatures: $this->nonEmpty($stream['profile'] ?? null),
            duration          : $duration,
            bitRate           : Cast::toIntOrNull($stream['bit_rate'] ?? $tags['BPS'] ?? null),
            channels          : Cast::toIntOrNull($stream['channels'] ?? null),
            // ffprobe's "5.1" is a layout name rather than mediainfo's position list
            // "C L R Ls Rs LFE". It is stored anyway, because it is true and the column's
            // alternative is nothing. channel_positions has no ffprobe source and stays NULL.
            channelLayout     : $this->nonEmpty($stream['channel_layout'] ?? null),
            samplingRate      : $samplingRate,
            samplingCount     : $this->samplingCount($duration, $samplingRate),
            bitDepth          : Cast::toPositiveIntOrNull($stream['bits_per_raw_sample'] ?? $stream['bits_per_sample'] ?? null),
            compressionMode   : $codecName !== '' ? FfprobeVocabulary::compressionMode($codecName) : null,
            delay             : Cast::toFloatOrNull($stream['start_time'] ?? null),
            streamSize        : Cast::toIntOrNull($tags['NUMBER_OF_BYTES'] ?? null),
            title             : $this->nonEmpty($tags['title'] ?? null),
            encodedLibrary    : $this->nonEmpty($tags['encoder'] ?? null),
            language          : $language,
            languageNormalized: $normalized,
            default           : $this->flag($disposition, 'default'),
            forced            : $this->flag($disposition, 'forced'),
        );
    }

    /**
     * @param array<string, mixed> $stream
     */
    private function parseText(array $stream, int $mediaFileId, int $streamKindOrder, string $formatName): MediaInfoText
    {
        $codecName = Cast::toString($stream['codec_name'] ?? '');
        $tags = $this->normalizeTagKeys(Cast::toStringKeyedArray($stream['tags'] ?? null, dropEmptyKeys: true));
        $disposition = Cast::toStringKeyedArray($stream['disposition'] ?? null, dropEmptyKeys: true);
        [$language, $normalized] = $this->parseLanguage($tags['language'] ?? null);

        return new MediaInfoText(
            mediaFileId       : $mediaFileId,
            streamOrder       : Cast::toIntOrNull($stream['index'] ?? null),
            streamKindOrder   : $streamKindOrder,
            format            : $codecName !== '' ? FfprobeVocabulary::subtitleFormat($codecName, $formatName) : null,
            duration          : $this->streamDuration($stream, $tags),
            bitRate           : Cast::toIntOrNull($tags['BPS'] ?? null),
            frameCount        : Cast::toIntOrNull($tags['NUMBER_OF_FRAMES'] ?? null),
            streamSize        : Cast::toIntOrNull($tags['NUMBER_OF_BYTES'] ?? null),
            title             : $this->nonEmpty($tags['title'] ?? null),
            language          : $language,
            languageNormalized: $normalized,
            default           : $this->flag($disposition, 'default'),
            forced            : $this->flag($disposition, 'forced'),
        );
    }

    /**
     * The tag map as {@see MusicTagNormalizer} expects to receive it.
     *
     * The normalizer stays the single authority on what a music tag means, and this fixes
     * the dialect it arrives in. Three transformations, each checked against a real
     * Picard-tagged MP3:
     *
     *  1. Key folding, applied earlier in {@see normalizeTagKeys()}. ffprobe writes TXXX
     *     descriptions verbatim and space-separated, such as `"MusicBrainz Album Id"`,
     *     `"Acoustid Id"` and `artist-sort`. Folding ` ` and `-` to `_` lands every one on a
     *     spelling the normalizer already lists, so it needs no new dialect entry.
     *  2. {@see ID3_FRAME_ALIASES} for the frames ffmpeg leaves as raw four-character IDs.
     *  3. {@see POSITION_TAG_RENAMES} for the `track` collision; see that constant.
     *
     * @param array<string, mixed> $tags Already key-normalized.
     * @return array<string, mixed>
     */
    private function musicTags(array $tags): array
    {
        $out = [];
        foreach ($tags as $key => $value) {
            if (in_array($key, self::GENERAL_ONLY_TAGS, true)) {
                continue;
            }
            $out[self::ID3_FRAME_ALIASES[$key] ?? self::POSITION_TAG_RENAMES[$key] ?? $key] = $value;
        }

        return $out;
    }

    /**
     * mediainfo's `Cover` / `Cover_Type` / `Cover_Mime` fields, synthesized from the
     * embedded picture stream.
     *
     * mediainfo reports these as General-track fields, 94.5% to 94.8% filled on this
     * library. ffprobe has no equivalent tag, and every fact they carry is in the
     * attached-picture stream: its existence, the ID3 picture type in its `comment` tag, and
     * its codec. The key names are the ones {@see MusicTagNormalizer} resolves, so this
     * feeds the same normalizer rather than reaching into the music model.
     *
     * @param array<string, mixed> $stream
     * @return array<string, mixed>
     */
    private function coverTags(array $stream, string $codecName): array
    {
        $tags = $this->normalizeTagKeys(Cast::toStringKeyedArray($stream['tags'] ?? null, dropEmptyKeys: true));
        $cover = ['Cover' => 'Yes'];

        $type = $this->nonEmpty($tags['comment'] ?? null);
        if ($type !== null) {
            $cover['Cover_Type'] = $type;
        }
        $mime = FfprobeVocabulary::imageMimeType($codecName);
        if ($mime !== null) {
            $cover['Cover_Mime'] = $mime;
        }

        return $cover;
    }

    /**
     * Folds spaces and hyphens to underscores, and changes no case, so ffprobe's spelling of
     * a tag matches mediainfo's. See {@see musicTags()} step 1. Values are left untouched.
     *
     * @param array<string, mixed> $tags
     * @return array<string, mixed>
     */
    private function normalizeTagKeys(array $tags): array
    {
        $out = [];
        foreach ($tags as $key => $value) {
            $out[str_replace([' ', '-'], '_', $key)] = $value;
        }

        return $out;
    }

    /**
     * Drops acoustic fingerprints, as {@see MediaInfoJsonParser} does. They are about 3 KB
     * each, which at this library's scale is about a gigabyte of unqueryable blob. It is the
     * one field discarded rather than routed.
     *
     * @param array<string, mixed> $tags
     * @return array<string, mixed>
     */
    private function stripFingerprints(array $tags): array
    {
        foreach (array_keys($tags) as $key) {
            if (in_array(strtolower($key), MusicTagNormalizer::FINGERPRINT_EXTRA_KEYS, true)) {
                unset($tags[$key]);
            }
        }

        return $tags;
    }

    /**
     * `'ffprobe 7.1.5-0+deb13u1'`, or null when the output carries no version.
     *
     * @param array<string, mixed> $json
     */
    private function proberVersion(array $json): ?string
    {
        $programVersion = Cast::toStringKeyedArray($json['program_version'] ?? null, dropEmptyKeys: true);
        $version = $this->nonEmpty($programVersion['version'] ?? null);
        if ($version === null) {
            return null;
        }

        // Windows builds report a 49-character git description, and the column holds short
        // strings such as "23.11" for mediainfo rows, so it stays bounded.
        return substr('ffprobe ' . $version, 0, 64);
    }

    /**
     * Samples in an audio stream, being duration times rate, and only when that product is
     * an int.
     *
     * ffprobe's `duration` is whatever the container said, and a corrupt header can say
     * `1e300`. `(int)round(1e300 * 48000)` is not representable, which PHP 8.5 answers with
     * a runtime warning and an arbitrary integer: a warning nobody sees on a scan and a
     * sample count that is fiction. Out of range means the duration was not a duration, so
     * the column stays NULL, as every other unavailable ffprobe field here does.
     *
     * The upper bound is `<` rather than `<=`. `(float)PHP_INT_MAX` is not PHP_INT_MAX:
     * 2^63-1 has no double representation, so the cast rounds up to 2^63, which is itself
     * not representable as an int. Written `<=`, this guard admits the one float it exists
     * to refuse, and `duration = "192153584101141.16"` at 48 kHz lands `round()` exactly on
     * it, giving a warning and then `int(-9223372036854775808)`, a negative sample count out
     * of the check meant to stop one. Every integral double strictly below 2^63 casts
     * exactly, so `<` is the exact bound.
     *
     * Two comparisons rather than three. An `is_finite()` guard is dead code here, because
     * the pair rejects every non-finite value: `INF` fails the upper bound, `-INF` fails the
     * lower, and `NAN` fails both, since every comparison against NAN is false.
     */
    private function samplingCount(?float $duration, ?int $samplingRate): ?int
    {
        if ($duration === null || $samplingRate === null) {
            return null;
        }

        $samples = round($duration * $samplingRate);

        return $samples >= 0.0 && $samples < (float) PHP_INT_MAX ? (int) $samples : null;
    }

    /**
     * A stream's duration in seconds.
     *
     * ffprobe reports `duration` per stream for MP3 and MP4 and not for Matroska, where the
     * value lives in the `DURATION` statistics tag as `"00:01:23.750708333"`. Without the
     * second reading, every recovered MKV track loses a fully filled column.
     *
     * @param array<string, mixed> $stream
     * @param array<string, mixed> $tags
     */
    private function streamDuration(array $stream, array $tags): ?float
    {
        $duration = Cast::toFloatOrNull($stream['duration'] ?? null);
        if ($duration !== null) {
            return $duration;
        }

        $tagged = $this->nonEmpty($tags['DURATION'] ?? null);
        if ($tagged === null || preg_match('/^(\d+):(\d{2}):(\d{2}(?:\.\d+)?)$/', $tagged, $m) !== 1) {
            return null;
        }

        return ((int) $m[1] * 3600) + ((int) $m[2] * 60) + (float) $m[3];
    }

    /**
     * mediainfo's FrameRate with its exact numerator and denominator, from ffprobe's
     * `"24000/1001"`.
     *
     * @param array<string, mixed> $stream
     * @return array{0: ?float, 1: ?int, 2: ?int}
     */
    private function frameRate(array $stream): array
    {
        $raw = $this->nonEmpty($stream['r_frame_rate'] ?? null);
        if ($raw === null || preg_match('#^(\d+)/(\d+)$#', $raw, $m) !== 1) {
            return [null, null, null];
        }

        $num = (int) $m[1];
        $den = (int) $m[2];
        // "0/0" is ffprobe's not-applicable value, carried by audio and subtitle streams.
        if ($num === 0 || $den === 0) {
            return [null, null, null];
        }

        return [round($num / $den, 3), $num, $den];
    }

    /** ffprobe's `"16:9"` as mediainfo's `1.778`. */
    private function ratioToDecimal(mixed $value): ?float
    {
        $raw = $this->nonEmpty($value);
        if ($raw === null || preg_match('#^(\d+):(\d+)$#', $raw, $m) !== 1) {
            return null;
        }

        $den = (int) $m[2];

        return $den === 0 ? null : round((int) $m[1] / $den, 3);
    }

    /** @param array<string, mixed> $format */
    private function fileExtension(array $format): ?string
    {
        $filename = $this->nonEmpty($format['filename'] ?? null);
        if ($filename === null) {
            return null;
        }

        $extension = FileExtension::of($filename);

        return $extension === '' ? null : strtolower($extension);
    }

    /**
     * A disposition flag as a nullable bool. ffprobe emits the whole disposition block, so
     * an absent key means the stream kind has no such concept, which is null rather than
     * false.
     *
     * @param array<string, mixed> $disposition
     */
    private function flag(array $disposition, string $key): ?bool
    {
        return isset($disposition[$key]) ? Cast::toInt($disposition[$key]) === 1 : null;
    }

    /** @return array{0:?string,1:?string} */
    private function parseLanguage(mixed $value): array
    {
        $language = $this->nonEmpty($value);
        if ($language === null || strtolower($language) === 'und') {
            return [null, null];
        }

        return [$language, $this->languageUtils->normalizeToIso2($language)];
    }

    private function nonEmpty(mixed $value): ?string
    {
        if ($value === null || is_array($value)) {
            return null;
        }
        $string = trim(Cast::toString($value));

        return $string === '' ? null : $string;
    }

}
