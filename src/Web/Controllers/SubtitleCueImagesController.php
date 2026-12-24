<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\ImageTracks;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\Files\PlayableFileLocator;

/**
 * The images of the cues of an image-based subtitle track, which the Spelling step of Edit Subtitles shows
 * over the text.
 *
 * The step asks for the images near the screen, a few dozen at a time. Each is drawn from the copy of the
 * track the step had made when it opened, and none is kept.
 */
final class SubtitleCueImagesController
{
    /** The most images one request asks for, which is more than two screens of cues hold. */
    public const int MOST = 60;

    public function __construct(
        private readonly PlayableFileLocator $playableFileLocator,
        private readonly ImageTracks $images,
        private readonly SubtitleInventoryService $inventory,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * GET /ui/subtitles/cue-images?media_file_id=N&track=T&cues=4,5,6
     *
     * `track` is the place of the track among the video's subtitle tracks and each number of `cues` that of a
     * cue in the track, all counted from 0. The answer names each image by its cue: a PNG in base64, its
     * size, and `own` for one in its own colors rather than as gray ink. The file is held to the rule every
     * request for a file of a library is.
     */
    public function images(Request $request): Response
    {
        $mediaFileId = $request->getIntQuery('media_file_id', 0);
        $track = $request->getIntQuery('track', -1);
        $asked = explode(',', $request->getStringQuery('cues'));
        $numbers = array_values(array_unique(array_map(intval(...), array_filter($asked, ctype_digit(...)))));
        if ($mediaFileId < 1 || $track < 0 || $numbers === [] || count($numbers) > self::MOST || count(array_filter($asked, ctype_digit(...))) !== count($asked)) {
            $this->logger->notice('Images of cues were asked for with no media_file_id, track, or cues, or with too many cues.', self::category());

            return ApiResponder::error('A media_file_id, a track, and up to ' . self::MOST . ' cues are required', 400, 'validation_error');
        }
        $located = $this->playableFileLocator->locate($mediaFileId, '[SubtitleCueImagesController] images', allowTrashedCopy: false);
        if ($located instanceof Response) {
            return $located;
        }
        $drawn = $this->images->draw($mediaFileId, $located, $track, $numbers)?->log($this->resultHandler, __METHOD__);
        if ($drawn === null) {
            return $this->notCopied($mediaFileId, $track);
        }
        if ($drawn->isFailure()) {
            return ApiResponder::error('The images could not be read.', 500, 'server_error');
        }
        $images = $drawn->getValue();
        if ($images === []) {
            return ApiResponder::error('The subtitle track has no cue ' . CountFormatter::format($numbers[0] + 1) . '.', 404, 'not_found');
        }

        return ApiResponder::ok(['images' => array_map(static fn(array $image): array => ['png' => base64_encode($image['png'])] + $image, $images)])
            ->withHeader('Cache-Control', 'no-store');
    }

    /** No copy of the track is kept, because the video has no such track, or it changed, or the copy was cleared away. */
    private function notCopied(int $mediaFileId, int $track): Response
    {
        $tracks = $this->inventory->tracksOf([$mediaFileId])->log($this->resultHandler, __METHOD__);
        $source = $tracks->isFailure() ? null : array_values(array_filter($tracks->getValue()[$mediaFileId] ?? [], static fn(SubtitleSource $source): bool => !$source->isExternal()))[$track] ?? null;
        $this->logger->notice('Images of cues were asked for of a track that is not copied: media_file_id=' . $mediaFileId . ' track=' . $track, self::category());

        return $source?->isImageBased() === true
            ? ApiResponder::error('The images of the track have to be read again.', 409, 'images_not_ready')
            : ApiResponder::error('The video has no such image-based subtitle track.', 404, 'not_found');
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
