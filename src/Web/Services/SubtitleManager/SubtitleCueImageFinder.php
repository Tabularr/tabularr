<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextState;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\ImageTracks;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Ocr\CueImageMap;
use App\MediaProcessing\Subtitles\Ocr\OcrReading;
use App\MediaProcessing\Subtitles\Ocr\OcrReadingStore;
use App\Web\Http\Response;
use App\Web\Services\Files\PlayableFileLocator;

/**
 * Finds the image-based track of a video that a subtitle was made from, for the Spelling step, which shows
 * each cue's image over its text.
 *
 * The track is looked for in the video of the library, also for a subtitle that waits in Staged Files,
 * because that video keeps its image-based tracks until the person accepts the output. The kept reading of
 * the subtitle names the track for certain. A subtitle without one, as one an earlier version made, belongs to
 * a track of its own language whose cues start when its own do.
 *
 * @phpstan-type CueImages array{state: 'ready'|'pending'|'none', reason: string, track: int, letter: int, cues: list<array{0: int, 1: int, 2: int, 3: int, 4: list<list<int>>}>}
 */
final readonly class SubtitleCueImageFinder
{
    public const string NOT_FROM_IMAGES = 'This subtitle was not made from an image-based track of its video, so there is no image to show.';

    public const string TRACK_GONE = 'The image-based track this subtitle was made from is no longer in the video, so there is no image to show.';

    public const string VIDEO_GONE = 'The video is not there, so its images cannot be shown.';

    public const string VIDEO_AWAY = 'The storage holding the video is not reachable, so its images cannot be shown.';

    public const string UNREADABLE = 'The images could not be read out of the video.';

    /** The share of a subtitle's cues that have to start with an image of a track for the track to be its own. */
    private const float SAME_STARTS = 0.6;

    public function __construct(
        private ImageTracks $images,
        private OcrReadingStore $readings,
        private PlayableFileLocator $locator,
        private SubtitleTrackText $trackText,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The images of the cues of a subtitle: when each shows, on the subtitle's own clock, its size, and its
     * lines, or that they are being read, or why there are none.
     *
     * @param list<array{start: int, text: string}> $cues The cues of the subtitle's file.
     * @return CueImages
     */
    public function find(VideoSubtitles $video, SubtitleSource $source, array $cues): array
    {
        $path = $this->locator->locate($video->videoId, 'subtitleCueImages', allowTrashedCopy: false);
        if ($path instanceof Response) {
            return self::none($path->getStatusCode() === 503 ? self::VIDEO_AWAY : self::VIDEO_GONE);
        }
        // A track inside a video is read on the clock the video plays on, and the images on the file's own.
        $shift = $source->isExternal() ? 0 : $this->trackText->shiftMs($source->path);
        $onFileClock = array_map(static fn(array $cue): array => ['start' => $cue['start'] + $shift, 'text' => $cue['text']], $cues);
        $found = $this->readings->find($onFileClock)->log($this->resultHandler, __METHOD__);
        $reading = $found->isSuccess() ? $found->getValue() : null;

        $likely = null;
        $failed = false;
        foreach (self::candidates($video, $source) as $ordinal => $track) {
            $lookup = $this->images->lookup($video->videoId, $path, $ordinal, $track->streamOrder, $track->format);
            if ($lookup->state === EmbeddedTextState::Pending) {
                return ['state' => 'pending', 'reason' => '', 'track' => $ordinal, 'letter' => 0, 'cues' => []];
            }
            if ($lookup->map === null) {
                $failed = true;
                continue;
            }
            if ($reading instanceof OcrReading && $lookup->map->trackKey($reading->language) === $reading->trackKey) {
                return self::ready($ordinal, $lookup->map, $shift);
            }
            if ($likely === null && self::startTogether($onFileClock, $lookup->map)) {
                $likely = self::ready($ordinal, $lookup->map, $shift);
            }
        }

        return $likely ?? self::none(match (true) {
            $failed => self::UNREADABLE,
            $reading instanceof OcrReading => self::TRACK_GONE,
            default => self::NOT_FROM_IMAGES,
        });
    }

    /**
     * The image-based tracks of the video that may be the subtitle's, by their place among its subtitle
     * tracks: every one whose language is the subtitle's, or is not known on either side.
     *
     * @return array<int, SubtitleSource>
     */
    public static function candidates(VideoSubtitles $video, SubtitleSource $source): array
    {
        $tracks = array_values(array_filter($video->sources, static fn(SubtitleSource $track): bool => !$track->isExternal() && !$track->isWaiting()));

        return array_filter($tracks, static fn(SubtitleSource $track): bool => $track->isImageBased()
            && ($track->languageCode === $source->languageCode || $track->languageCode === '' || $source->languageCode === ''));
    }

    /** @param list<array{start: int, text: string}> $cues */
    private static function startTogether(array $cues, CueImageMap $map): bool
    {
        $starts = array_fill_keys(array_column($map->cues, 'start'), true);
        $same = count(array_filter($cues, static fn(array $cue): bool => isset($starts[$cue['start']])));

        return $same > 0 && $same >= self::SAME_STARTS * count($cues);
    }

    /** @return CueImages */
    private static function ready(int $ordinal, CueImageMap $map, int $shift): array
    {
        return [
            'state' => 'ready',
            'reason' => '',
            'track' => $ordinal,
            'letter' => $map->letter,
            'cues' => array_map(static fn(array $cue): array => [
                $cue['start'] - $shift, $cue['end'] - $shift, $cue['width'], $cue['height'],
                array_map(static fn(array $line): array => array_values($line), $cue['lines']),
            ], $map->cues),
        ];
    }

    /** @return CueImages */
    private static function none(string $reason): array
    {
        return ['state' => 'none', 'reason' => $reason, 'track' => -1, 'letter' => 0, 'cues' => []];
    }
}
