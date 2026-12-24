<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaProcessing\Pipeline\Services\Mp4ChapterStreams;
use App\MediaProcessing\Pipeline\Services\Mp4Timecode;

/**
 * The tracks of one container in file order, with what surrounds them.
 *
 * A rewrite reads the source's layout to plan the mux and the output's layout to prove it.
 * `chapterCount` counts chapter entries across every edition.
 *
 * A Matroska file that mkvmerge cannot read whole is read with ffprobe instead, which
 * `readWithFfprobe` marks, and written with ffmpeg. Such a layout also lists each attachment,
 * chapter, and file tag, and each track keeps its stream tags, because the proof compares all of
 * them with the output's, where mkvmerge's own copy keeps them by itself. Its tracks carry no UID,
 * because ffprobe reads none.
 */
final readonly class ContainerLayout
{
    /**
     * Tags a muxer writes of its own, or counts it takes again, which a rewrite changes and loses nothing by.
     */
    private const string WRITTEN_BY_THE_MUXER = '/^(encoder|duration|bps|number_of_frames|number_of_bytes|_statistics_[a-z_]+)(-[a-z]{2,3})?$/i';

    /**
     * @param list<ContainerTrack> $tracks
     * @param list<string> $attachments Each attachment as `file name (MIME type)`, read with ffprobe only.
     * @param list<int> $attachmentStreams The ffprobe stream index of each attachment that is no cover picture, which ffmpeg maps.
     * @param list<array{index: int, name: string, mimetype: string}> $covers Each picture attached as a cover, which ffmpeg attaches again from a file.
     * @param list<string> $chapters Each chapter as `start time title`, read with ffprobe only.
     * @param array<string, string> $tags The file's tags, read with ffprobe only, without those {@see WRITTEN_BY_THE_MUXER}.
     */
    public function __construct(
        public ContainerFormat $format,
        public array $tracks,
        public string $segmentUid = '',
        public int $attachmentCount = 0,
        public int $chapterCount = 0,
        public bool $readWithFfprobe = false,
        public array $attachments = [],
        public array $attachmentStreams = [],
        public array $covers = [],
        public array $chapters = [],
        public array $tags = [],
    ) {}

    /**
     * The layout ffprobe reports for a Matroska file mkvmerge cannot read whole. An attachment,
     * which ffprobe lists as a stream, and a picture attached as a cover, which it lists as a video
     * stream, are attachments and no tracks. A cover is kept apart, because ffmpeg writes it back
     * as a track when it is mapped, so {@see MatroskaCovers} takes it out to attach it again.
     *
     * @param array<mixed> $json The decoded output of `ffprobe -show_streams -show_chapters -show_format`.
     * @return Result<ContainerLayout>
     */
    public static function fromFfprobeMatroskaJson(array $json): Result
    {
        if (!is_array($json['streams'] ?? null) || $json['streams'] === []) {
            return Result::invalidMetadataFailure('ffprobe reports no streams.')->withCategory(LogCategory::forClass(self::class));
        }
        $tracks = [];
        $attachments = [];
        $attachmentStreams = [];
        $covers = [];
        foreach ($json['streams'] as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            $disposition = is_array($stream['disposition'] ?? null) ? $stream['disposition'] : [];
            $isCover = Cast::toInt($disposition['attached_pic'] ?? 0) === 1;
            if (Cast::toString($stream['codec_type'] ?? '') === 'attachment' || $isCover) {
                $tags = is_array($stream['tags'] ?? null) ? $stream['tags'] : [];
                $name = Cast::toString($tags['filename'] ?? '');
                $mimetype = Cast::toString($tags['mimetype'] ?? '');
                $attachments[] = $name . ' (' . $mimetype . ')';
                if ($isCover) {
                    $covers[] = ['index' => Cast::toInt($stream['index'] ?? -1, -1), 'name' => $name, 'mimetype' => $mimetype];
                } else {
                    $attachmentStreams[] = Cast::toInt($stream['index'] ?? -1, -1);
                }
                continue;
            }
            $tracks[] = self::ffprobeStream($stream, false, [], true);
        }
        $chapters = [];
        foreach (is_array($json['chapters'] ?? null) ? $json['chapters'] : [] as $chapter) {
            if (is_array($chapter)) {
                $tags = is_array($chapter['tags'] ?? null) ? $chapter['tags'] : [];
                $chapters[] = Cast::toString($chapter['start_time'] ?? '') . ' ' . Cast::toString($tags['title'] ?? '');
            }
        }
        $format = is_array($json['format'] ?? null) ? $json['format'] : [];

        return Result::successWithObject(new self(
            ContainerFormat::Matroska,
            $tracks,
            attachmentCount: count($attachments),
            chapterCount: count($chapters),
            readWithFfprobe: true,
            attachments: $attachments,
            attachmentStreams: $attachmentStreams,
            covers: $covers,
            chapters: $chapters,
            tags: self::keptTags(is_array($format['tags'] ?? null) ? $format['tags'] : []),
        ));
    }

    /**
     * Tags as strings by name, without those a muxer writes of its own.
     *
     * @param array<mixed> $tags
     * @return array<string, string>
     */
    public static function keptTags(array $tags): array
    {
        $kept = [];
        foreach ($tags as $name => $value) {
            if (preg_match(self::WRITTEN_BY_THE_MUXER, (string) $name) !== 1) {
                $kept[(string) $name] = Cast::toString($value);
            }
        }
        ksort($kept);

        return $kept;
    }

    /**
     * The layout `mkvmerge -J` reports for a Matroska file.
     *
     * @param array<mixed> $json The decoded identification, with big integers as strings.
     * @return Result<ContainerLayout>
     */
    public static function fromMkvMergeJson(array $json): Result
    {
        $container = is_array($json['container'] ?? null) ? $json['container'] : [];
        if (Cast::toString($container['type'] ?? '') !== 'Matroska') {
            return Result::invalidMetadataFailure(
                'mkvmerge does not identify the file as Matroska: ' . Cast::toString($container['type'] ?? 'unknown'),
            )->withCategory(LogCategory::forClass(self::class));
        }
        $containerProperties = is_array($container['properties'] ?? null) ? $container['properties'] : [];

        $tracks = [];
        foreach (is_array($json['tracks'] ?? null) ? $json['tracks'] : [] as $track) {
            if (!is_array($track)) {
                continue;
            }
            $tracks[] = self::mkvMergeTrack($track);
        }

        $chapterCount = 0;
        foreach (is_array($json['chapters'] ?? null) ? $json['chapters'] : [] as $edition) {
            $chapterCount += is_array($edition) ? Cast::toInt($edition['num_entries'] ?? 0) : 0;
        }

        return Result::successWithObject(new self(
            ContainerFormat::Matroska,
            $tracks,
            Cast::toString($containerProperties['segment_uid'] ?? ''),
            is_array($json['attachments'] ?? null) ? count($json['attachments']) : 0,
            $chapterCount,
        ));
    }

    /**
     * The layout `ffprobe -show_streams -show_chapters` reports for an MP4 family file.
     *
     * @param array<mixed> $json The decoded ffprobe output.
     * @param array<int, string> $titles The track titles MediaInfo reads, by stream index.
     * @return Result<ContainerLayout>
     */
    public static function fromFfprobeJson(array $json, array $titles = []): Result
    {
        if (!is_array($json['streams'] ?? null) || $json['streams'] === []) {
            return Result::invalidMetadataFailure('ffprobe reports no streams.')->withCategory(LogCategory::forClass(self::class));
        }
        $chapterCount = is_array($json['chapters'] ?? null) ? count($json['chapters']) : 0;

        $tracks = [];
        foreach ($json['streams'] as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            $tracks[] = self::ffprobeStream($stream, $chapterCount > 0, $titles);
        }

        return Result::successWithObject(new self(ContainerFormat::Mp4, $tracks, chapterCount: $chapterCount));
    }

    /** The track at a container index, or null when the container has none there. */
    public function track(int $index): ?ContainerTrack
    {
        foreach ($this->tracks as $track) {
            if ($track->index === $index) {
                return $track;
            }
        }

        return null;
    }

    /** The subtitle track at a position among the subtitle tracks, counted from 0. */
    public function subtitle(int $ordinal): ?ContainerTrack
    {
        $subtitles = array_values(array_filter($this->tracks, static fn(ContainerTrack $track): bool => $track->isSubtitle()));

        return $subtitles[$ordinal] ?? null;
    }

    /** @param array<mixed> $track */
    private static function mkvMergeTrack(array $track): ContainerTrack
    {
        $p = is_array($track['properties'] ?? null) ? $track['properties'] : [];
        $isoLanguage = Cast::toString($p['language'] ?? '');
        $language = Cast::toString($p['language_ietf'] ?? '');

        return new ContainerTrack(
            Cast::toInt($track['id'] ?? -1, -1),
            TrackKind::fromToolType(Cast::toString($track['type'] ?? '')),
            Cast::toString($p['codec_id'] ?? ''),
            Cast::toString($p['uid'] ?? ''),
            $isoLanguage,
            new TrackProperties(
                language: $language !== '' ? $language : $isoLanguage,
                name: Cast::toString($p['track_name'] ?? ''),
                default: Cast::toBool($p['default_track'] ?? false),
                enabled: Cast::toBool($p['enabled_track'] ?? true, true),
                forced: Cast::toBool($p['forced_track'] ?? false),
                hearingImpaired: self::flagIn($p, 'flag_hearing_impaired'),
                visualImpaired: self::flagIn($p, 'flag_visual_impaired'),
                textDescriptions: self::flagIn($p, 'flag_text_descriptions'),
                original: self::flagIn($p, 'flag_original'),
                commentary: self::flagIn($p, 'flag_commentary'),
            ),
            in_array('0', explode(',', Cast::toString($p['content_encoding_algorithms'] ?? '')), true),
        );
    }

    /**
     * A flag a Matroska track may leave out, or null when it does.
     *
     * @param array<mixed> $properties
     */
    private static function flagIn(array $properties, string $flag): ?bool
    {
        return isset($properties[$flag]) ? Cast::toBool($properties[$flag]) : null;
    }

    /**
     * A Matroska stream keeps only the tags {@see keptTags()} keeps, because a replaced stream
     * carries them over, and a count of the old track would be wrong for the new one.
     *
     * @param array<mixed> $stream
     * @param array<int, string> $titles
     */
    private static function ffprobeStream(array $stream, bool $hasChapters, array $titles, bool $matroska = false): ContainerTrack
    {
        $disposition = is_array($stream['disposition'] ?? null) ? $stream['disposition'] : [];
        $tags = [];
        foreach (is_array($stream['tags'] ?? null) ? $stream['tags'] : [] as $key => $value) {
            $tags[(string) $key] = Cast::toString($value);
        }
        if ($matroska) {
            $tags = self::keptTags($tags);
        }

        $kind = TrackKind::fromToolType(Cast::toString($stream['codec_type'] ?? ''));
        if ($hasChapters && Mp4ChapterStreams::isChapterText($stream)) {
            $kind = TrackKind::Chapters;
        } elseif (Mp4Timecode::isTimecode($stream)) {
            $kind = TrackKind::Timecode;
        }
        $language = $tags['language'] ?? '';

        $index = Cast::toInt($stream['index'] ?? -1, -1);

        return new ContainerTrack(
            $index,
            $kind,
            Cast::toString($stream['codec_name'] ?? ''),
            '',
            $language,
            new TrackProperties(
                language: $language,
                name: $titles[$index] ?? $tags['title'] ?? $tags['name'] ?? '',
                default: Cast::toBool($disposition['default'] ?? false),
                enabled: true,
                forced: Cast::toBool($disposition['forced'] ?? false),
                hearingImpaired: Cast::toBool($disposition['hearing_impaired'] ?? false),
                visualImpaired: Cast::toBool($disposition['visual_impaired'] ?? false),
                textDescriptions: Cast::toBool($disposition['descriptions'] ?? false),
                original: Cast::toBool($disposition['original'] ?? false),
                commentary: Cast::toBool($disposition['comment'] ?? false),
            ),
            tags: $tags,
        );
    }
}
