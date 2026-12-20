<?php

declare(strict_types=1);

namespace App\Web\Services\Subtitles;

use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;

/**
 * Finds the subtitle source a request names by its {@see SubtitleSource::key()}.
 *
 * The key is looked up in its video's inventory rather than trusted, so an external path
 * the request carries is read only when the listing of the video's folder holds it.
 */
final readonly class SubtitleSourceLocator
{
    private const string KEY_PATTERN = '/^(?:external|embedded|staged):(\d+):./s';

    public function __construct(
        private SubtitleInventoryService $inventory,
        private ResultHandler $resultHandler,
    ) {}

    /** @return Result<LocatedSubtitleSource> */
    public function locate(string $key): Result
    {
        if (preg_match(self::KEY_PATTERN, $key, $match) !== 1 || (int) $match[1] < 1) {
            return Result::invalidArgumentFailure('Not a subtitle source key: ' . $key, LogLevel::Notice)->withCategory(LogChannel::SUBTITLE_PREVIEW);
        }

        $inventory = $this->inventory->forVideos([(int) $match[1]])->log($this->resultHandler, __METHOD__);
        if ($inventory->isFailure()) {
            return $inventory;
        }

        $source = $inventory->getValue()->find($key);
        $video = $source === null ? null : array_find($inventory->getValue()->videos, static fn(VideoSubtitles $video): bool => $video->videoId === $source->videoId);
        if ($source !== null && $video !== null) {
            return Result::successWithObject(new LocatedSubtitleSource($video, $source), 'Subtitle source found.', LogLevel::Debug)
                ->withCategory(LogChannel::SUBTITLE_PREVIEW);
        }

        return Result::fileNotFoundFailure('The video has no subtitle source ' . $key . '.', LogLevel::Notice)->withCategory(LogChannel::SUBTITLE_PREVIEW);
    }
}
