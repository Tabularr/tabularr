<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCueReader;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextState;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;

/**
 * Reads where the cues of subtitle tracks inside a video really start and stop, for the New
 * Subtitles page, through the embedded text cache that Edit Subtitles' preview reads.
 *
 * MediaInfo's length of a track runs from its first cue to the end of its last, so a track
 * whose first cue comes late looks as if it stopped early. Reading the cues answers where the
 * last one ends. The cache never makes a caller wait on a demux: a video whose tracks are not
 * extracted yet answers pending and starts one extraction in a detached worker, which publishes
 * its end on {@see \App\Realtime\Mercure\MercureTopics::embeddedText()}, and a video that was
 * extracted before answers at once from disk. A video that cannot be read, or a track with no
 * readable cues, answers failed, and the caller measures the track from MediaInfo. A video whose
 * tracks no extraction could read is not read again for it.
 *
 * A text track's file is read as a subtitle file is, through {@see SubtitleContentFactsReader},
 * so the cleaner, the checks for long lines and text errors, and the language check run on its
 * text, and the row can show the green check once they found nothing. An image track holds no
 * text, so its facts give the cues alone and say that those checks cannot run on it. A caller
 * that may not start a read of the video asks with `$startsExtraction` off, and a video not
 * extracted yet then answers pending without starting one.
 *
 * It is non-final so a test of the page can answer for the cache.
 */
class EmbeddedTrackCueFacts
{
    public function __construct(
        private readonly EmbeddedTextCache $cache,
        private readonly EmbeddedTextCueReader $cueReader,
        private readonly LoggerInterface $logger,
        private readonly SubtitleContentFactsReader $reader,
    ) {}

    /**
     * What each of these tracks of one video holds, by stream order.
     *
     * @param array<int, string|null> $tracks each track's UID by its stream order, or null when MediaInfo read no UID
     * @param string $imageNote why the cleaner and the checks of the text do not run on an image track, a whole sentence
     * @param bool $startsExtraction whether a video not extracted yet starts its extraction, or only answers pending
     * @return array<int, EmbeddedTrackCueRead>
     */
    public function read(int $videoId, string $videoPath, array $tracks, string $imageNote, bool $startsExtraction = true): array
    {
        if ($tracks === []) {
            return [];
        }
        if (!$startsExtraction) {
            $ready = $this->cache->ready($videoId, $videoPath);
            if ($ready === null) {
                return array_map(static fn(): EmbeddedTrackCueRead => EmbeddedTrackCueRead::pending(), $tracks);
            }
        }
        $lookup = $this->cache->lookup($videoId, $videoPath, retriesLasting: false);
        if ($lookup->state === EmbeddedTextState::Pending) {
            return array_map(static fn(): EmbeddedTrackCueRead => EmbeddedTrackCueRead::pending(), $tracks);
        }
        $manifest = $lookup->manifest;
        if ($manifest === null) {
            $this->logger->verbose(NameMark::fromStars('*New Subtitles* could not read the tracks of ') . LogText::path($videoPath) . ': ' . $lookup->reason, LogCategory::forClass(self::class));

            return array_map(static fn(): EmbeddedTrackCueRead => EmbeddedTrackCueRead::failed(), $tracks);
        }

        $reads = [];
        foreach ($tracks as $streamOrder => $uniqueId) {
            $track = $manifest->findTrack($uniqueId, $streamOrder);
            if ($track === null || $track->kind === EmbeddedTextTrackKind::Unsupported) {
                $reads[$streamOrder] = EmbeddedTrackCueRead::failed();
                continue;
            }
            $cues = $this->cueReader->read($track, $this->cache->trackPath($manifest, $track));
            if ($cues->isFailure()) {
                $this->logger->verbose(NameMark::fromStars('*New Subtitles* could not read track ') . $streamOrder . ' of ' . LogText::path($videoPath) . ': ' . $cues->getMessage(), LogCategory::forClass(self::class));
                $reads[$streamOrder] = EmbeddedTrackCueRead::failed();
                continue;
            }
            $list = $cues->getValue();
            $path = $this->cache->trackPath($manifest, $track);
            $text = $track->kind === EmbeddedTextTrackKind::Text ? @file_get_contents(WindowsLongPath::forPhp($path)) : false;
            // A text track's text is read as a subtitle file's is. An image track's cues hold no
            // text, so it keeps their extent and says why nothing else was checked.
            $reads[$streamOrder] = EmbeddedTrackCueRead::read(is_string($text)
                ? $this->reader->read($text, TempDirectoryNames::extensionOf($path))
                : new SubtitleContentFacts($list->count(), $list->firstStartMs(), $list->lastEndMs(), null, $imageNote, ''));
        }

        return $reads;
    }
}
