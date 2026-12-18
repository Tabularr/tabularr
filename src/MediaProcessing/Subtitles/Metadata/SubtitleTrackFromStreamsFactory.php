<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Metadata;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\TempPathProvider;
use App\MediaInfo\Display\ServiceKind;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Parsing\FfprobeVocabulary;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;

/**
 * Builds the subtitle tracks of a non-MKV video for the ffmpeg path, one per subtitle stream
 * ffprobe lists, so a track's id is the `N` of `-map 0:s:N`.
 *
 * MediaInfo also lists a caption carried inside the video stream, such as EIA-608, as a text
 * track, and ffmpeg has no subtitle stream for it, so MediaInfo's list cannot number them. A
 * MediaInfo text track whose track id matches a stream's id still gives that track its
 * format, title, language and flags. A stream with no match takes ffprobe's own.
 */
class SubtitleTrackFromStreamsFactory
{
    /** The codec id a DVB stream's track takes, Matroska's, so every reader of a track names DVB one way. */
    private const string DVB_CODEC = 'S_DVBSUB';

    public function __construct(
        private readonly TempPathProvider     $tempPaths,
        private readonly LoggerInterface      $logger,
        private readonly SubtitleTrackFactory $subtitleTrackFactory,
        private readonly TaskRunFileFactory   $taskRunFileFactory,
    ) {}

    /**
     * One track per subtitle stream with a format the app writes, each numbered by its place
     * among the streams. A stream with no such format is left out and keeps its number.
     *
     * @param string $realPath The video, which names the temp files.
     * @param list<array<string, mixed>> $subtitleStreams ffprobe's subtitle streams, in order.
     * @param array<int, MediaInfoText> $textTracks The video's MediaInfo text tracks.
     * @param bool $withDvb Whether a DVB stream is kept too, as a track whose codec id is
     *     Matroska's `S_DVBSUB` and whose file is a transport stream, for the tasks that read
     *     picture subtitles, which copy it with FFmpeg. No other task writes a DVB track.
     */
    public function createCollection(string $realPath, array $subtitleStreams, array $textTracks = [], bool $withDvb = false): SubtitleTrackCollection
    {
        $byTrackId = [];
        foreach ($textTracks as $textTrack) {
            if ($textTrack->trackId !== null) {
                $byTrackId[$textTrack->trackId] = $textTrack;
            }
        }

        $tracks = [];
        $count = count($subtitleStreams);
        foreach (array_values($subtitleStreams) as $index => $stream) {
            $info = $byTrackId[self::streamTrackId($stream) ?? -1] ?? null;
            $codecId = $info->codecId ?? self::codecTag($stream);
            $extension = $info !== null ? SubtitleFormat::resolveExtension($info->codecId ?? '', $info->format) : '';
            if ($extension === '') {
                $extension = SubtitleFormat::resolveExtension(self::codecTag($stream), self::streamFormat($stream));
            }
            if ($extension === '' && $withDvb && self::isDvb($stream, $info)) {
                [$codecId, $extension] = [self::DVB_CODEC, 'ts'];
            }
            if ($extension === '') {
                $this->logger->verbose('Skipping subtitle stream ' . $index . ' with no format to write: codec=' . Cast::toString($stream['codec_name'] ?? 'none'));
                continue;
            }

            $tracks[] = $this->track($realPath, $index, $count, $stream, $info, $codecId, $extension);
        }

        return new SubtitleTrackCollection($tracks);
    }

    /**
     * @param array<string, mixed> $stream
     */
    private function track(string $realPath, int $index, int $count, array $stream, ?MediaInfoText $info, string $codecId, string $extension): SubtitleTrack
    {
        $tags = is_array($stream['tags'] ?? null) ? $stream['tags'] : [];
        $disposition = is_array($stream['disposition'] ?? null) ? $stream['disposition'] : [];
        $language = $info->language ?? Cast::toString($tags['language'] ?? '');
        $serviceKind = $info?->serviceKind;
        $flag = static fn(string $kind, string $key): bool => $serviceKind !== null
            ? ServiceKind::contains($serviceKind, $kind)
            : Cast::toInt($disposition[$key] ?? 0) === 1;

        $subtitlePath = $this->tempPaths->extractedTrackPath($realPath, '_track' . $index . '_[' . $language . '].' . $extension);

        $track = $this->subtitleTrackFactory->create();
        $track->setSourcePosition($index, $count);
        $track->setId($index);
        $track->setStreamOrder($info->streamOrder ?? Cast::toIntOrNull($stream['index'] ?? null));
        $track->setUid($info->uniqueId ?? '');
        $track->setCodecId($codecId);
        $track->setExtension($extension);
        $track->setLanguage($language);
        $track->setTitle($info->title ?? Cast::toString($tags['title'] ?? ''));
        $track->setDefault($info->default ?? Cast::toInt($disposition['default'] ?? 0) === 1);
        $track->setForced($info->forced ?? Cast::toInt($disposition['forced'] ?? 0) === 1);
        $track->setCommentary($flag('C', 'comment'));
        $track->setHearingImpaired($flag('HI', 'hearing_impaired'));
        $track->setOriginal($flag('O', 'original'));
        $track->setTextDescriptions(false);
        $track->setVisualImpaired($flag('VI', 'visual_impaired'));
        $track->setEnabled(true);
        // MediaInfo's stream size, which sizes the room a copy of the track needs in the temp folder.
        $track->setNumberOfBytes((string) ($info->streamSize ?? -1));
        $track->setSubtitleFile($this->taskRunFileFactory->createSubtitleFile($subtitlePath));

        return $track;
    }

    /** @param array<string, mixed> $stream */
    private static function isDvb(array $stream, ?MediaInfoText $info): bool
    {
        return Cast::toString($stream['codec_name'] ?? '') === 'dvb_subtitle' || strtolower($info->format ?? '') === 'dvb subtitle';
    }

    /**
     * The container track id ffprobe gives a stream, such as `0x3`, as MediaInfo numbers it.
     *
     * @param array<string, mixed> $stream
     */
    private static function streamTrackId(array $stream): ?int
    {
        $id = Cast::toString($stream['id'] ?? '');
        if (preg_match('/^0x[0-9a-f]+$/i', $id) === 1) {
            return (int) hexdec(substr($id, 2));
        }

        return ctype_digit($id) ? (int) $id : null;
    }

    /**
     * The stream's four-letter codec tag, such as `tx3g`, or empty when the container has none.
     *
     * @param array<string, mixed> $stream
     */
    private static function codecTag(array $stream): string
    {
        $tag = Cast::toString($stream['codec_tag_string'] ?? '');

        return preg_match('/^[A-Za-z0-9]{4}$/', $tag) === 1 ? $tag : '';
    }

    /**
     * The stream's format in MediaInfo's spelling. A text track in these containers is SubRip.
     *
     * @param array<string, mixed> $stream
     */
    private static function streamFormat(array $stream): string
    {
        $codecName = Cast::toString($stream['codec_name'] ?? '');

        return $codecName === 'subrip' ? 'SubRip' : FfprobeVocabulary::subtitleFormat($codecName, '');
    }
}
