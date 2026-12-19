<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Utils\NameMark;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\ExternalSubtitleReader;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\Web\Http\OpenedFile;
use App\Web\Http\Response;
use App\Web\Services\Subtitles\LocatedSubtitleSource;
use App\Web\Services\Subtitles\SubtitleFileLocator;
use App\Web\Services\Subtitles\SubtitlePreviewReader;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * Reads the text a step 2 preview runs its engine on.
 *
 * An external file is read once, from its real path, after its size is known.
 * {@see SubtitleFileLocator::locatePath()} holds it to the rule every file serve follows, so a
 * link to a file outside every library is not read, while an SRT file that waits in Staged Files
 * is read where its row says it waits. An embedded track comes from the embedded text cache,
 * which answers pending while the video is extracted.
 */
final readonly class SubtitleStepTextReader
{
    public function __construct(
        private SubtitlePreviewReader $reader,
        private ExternalSubtitleReader $externalReader,
        private SubtitleFileLocator $subtitleFiles,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    public function read(VideoSubtitles $video, SubtitleSource $source): SubtitleStepText
    {
        return $source->isExternal() ? $this->readExternal($source) : $this->readEmbedded($video, $source);
    }

    /** The text of an external subtitle, read from its real path once the locator allows it. */
    public function readExternal(SubtitleSource $source): SubtitleStepText
    {
        $realPath = $this->subtitleFiles->locatePath($source->path, 'subtitleStep');
        if ($realPath instanceof Response) {
            return SubtitleStepText::failed(match ($realPath->getStatusCode()) {
                403 => 'The file is a link to a file outside every library, which the preview does not read.',
                503 => 'The storage holding the file is not reachable.',
                default => 'The file is no longer beside the video.',
            });
        }
        $fingerprint = $this->externalReader->fingerprint($realPath)->log($this->resultHandler, __METHOD__);
        if ($fingerprint->isFailure()) {
            return SubtitleStepText::failed($fingerprint->isFileNotFoundFailure()
                ? 'The file is no longer beside the video.'
                : 'The storage holding the file is not reachable.');
        }
        if ($fingerprint->getValue()->size > SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES) {
            return SubtitleStepText::failed('The file is larger than 16 MB, which the preview does not read.');
        }

        $text = OpenedFile::contentsOf(WindowsLongPath::forPhp($realPath), true, SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES);
        if ($text === false) {
            $this->logger->warning(NameMark::fromStars('*Edit Subtitles* cannot read ') . LogText::path($source->path), LogChannel::SUBTITLE_MANAGER);

            return SubtitleStepText::failed('The file cannot be read.');
        }

        return SubtitleStepText::read($text, $source->path, $fingerprint->getValue());
    }

    private function readEmbedded(VideoSubtitles $video, SubtitleSource $source): SubtitleStepText
    {
        $content = $this->reader->read(new LocatedSubtitleSource($video, $source));
        if ($content->state === SubtitlePreviewState::Pending) {
            return SubtitleStepText::pending();
        }
        if ($content->state !== SubtitlePreviewState::Ready || $content->textPath === null) {
            return SubtitleStepText::failed($content->reason !== '' ? $content->reason : 'The track has no text.', $source->fingerprint);
        }

        $text = @file_get_contents($content->textPath);
        if ($text === false) {
            $this->logger->warning(NameMark::fromStars('*Edit Subtitles* cannot read the extracted track ') . LogText::path($content->textPath), LogChannel::SUBTITLE_MANAGER);

            return SubtitleStepText::failed('The extracted track cannot be read.', $source->fingerprint);
        }

        // An embedded track is dated by its video, as its plan entry is.
        return SubtitleStepText::read($text, $content->textPath, $source->fingerprint);
    }
}
