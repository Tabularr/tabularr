<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaProcessing\Pipeline\Services\Mp4ChapterStreams;

/**
 * The tracks of one container in file order, with what surrounds them.
 *
 * A rewrite reads the source's layout to plan the mux and the output's layout to prove it.
 * `chapterCount` counts chapter entries across every edition.
 */
final readonly class ContainerLayout
{
    /** @param list<ContainerTrack> $tracks */
    public function __construct(
        public ContainerFormat $format,
        public array $tracks,
        public string $segmentUid = '',
        public int $attachmentCount = 0,
        public int $chapterCount = 0,
    ) {}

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
                hearingImpaired: Cast::toBool($p['flag_hearing_impaired'] ?? false),
                visualImpaired: Cast::toBool($p['flag_visual_impaired'] ?? false),
                textDescriptions: Cast::toBool($p['flag_text_descriptions'] ?? false),
                original: Cast::toBool($p['flag_original'] ?? false),
                commentary: Cast::toBool($p['flag_commentary'] ?? false),
            ),
            in_array('0', explode(',', Cast::toString($p['content_encoding_algorithms'] ?? '')), true),
        );
    }

    /**
     * @param array<mixed> $stream
     * @param array<int, string> $titles
     */
    private static function ffprobeStream(array $stream, bool $hasChapters, array $titles): ContainerTrack
    {
        $disposition = is_array($stream['disposition'] ?? null) ? $stream['disposition'] : [];
        $tags = [];
        foreach (is_array($stream['tags'] ?? null) ? $stream['tags'] : [] as $key => $value) {
            $tags[(string) $key] = Cast::toString($value);
        }

        $kind = TrackKind::fromToolType(Cast::toString($stream['codec_type'] ?? ''));
        if ($hasChapters && Mp4ChapterStreams::isChapterText($stream)) {
            $kind = TrackKind::Chapters;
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
