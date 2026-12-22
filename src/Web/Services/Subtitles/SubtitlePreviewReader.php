<?php

declare(strict_types=1);

namespace App\Web\Services\Subtitles;

use App\Config\SettingsRegistry;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCueReader;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextState;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\PgsTimingReader;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use App\MediaProcessing\Subtitles\Inventory\ExternalSubtitleReader;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use App\Web\Http\OpenedFile;
use App\Web\Http\Response;

/**
 * Reads the cues of one subtitle source for the preview column, without waiting on a video.
 *
 * An external file is read once, from its real path behind the storage guard, after its size
 * is known. {@see SubtitleFileLocator::locatePath()} holds it to the rule every file serve
 * follows, so a link to a file outside every library is not read, while an SRT file that waits
 * in Staged Files is read where its row says it waits. An embedded track comes from the embedded
 * text cache, which answers pending while the video is extracted. A track of a copy that waits in
 * Staged Files is read out of the copy at once by {@see SubtitleTrackText}, because that cache keeps
 * the tracks of library files only. An external `.sup` reads as timing, as a PGS track does.
 */
final readonly class SubtitlePreviewReader
{
    public function __construct(
        private ExternalSubtitleReader $externalReader,
        private CueListLoader $cueListLoader,
        private SubtitleTextNormalizer $normalizer,
        private PgsTimingReader $pgsTimingReader,
        private CueFactory $cueFactory,
        private SubtitleFileLocator $subtitleFiles,
        private EmbeddedTextCache $embeddedTextCache,
        private EmbeddedTextCueReader $embeddedTextCueReader,
        private SubtitleTrackText $trackText,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    public function read(LocatedSubtitleSource $located): SubtitlePreviewContent
    {
        return match (true) {
            $located->source->isExternal() => $this->readExternal($located->source),
            $located->source->isWaitingTrack() => $this->readWaitingTrack($located->source),
            default => $this->readEmbedded($located),
        };
    }

    /**
     * The file holding the source's content without reading its cues, null when there is none
     * yet, as for a track still being extracted, or none the preview can use. An external file
     * comes back as its real path, or as the locator's refusal when it is a link to a file
     * outside every library.
     */
    public function file(LocatedSubtitleSource $located): SubtitleSourceFile|Response|null
    {
        $source = $located->source;
        if ($source->isExternal()) {
            $extension = strtolower(TempDirectoryNames::extensionOf($source->path));
            if ($extension !== 'sup' && !CueListLoader::canRead($extension)) {
                return null;
            }
            $realPath = $this->subtitleFiles->locatePath($source->path, 'subtitleFile');

            return $realPath instanceof Response ? $realPath : new SubtitleSourceFile($realPath, $extension === 'sup', true);
        }
        // A track of a copy that waits in Staged Files is read whole each time, and kept nowhere.
        if ($source->isWaitingTrack()) {
            return null;
        }

        $videoPath = $this->subtitleFiles->locate($source->videoId, 'subtitleFile');
        if ($videoPath instanceof Response) {
            return null;
        }
        $manifest = $this->embeddedTextCache->lookup($source->videoId, $videoPath)->manifest;
        $track = $manifest?->findTrack($source->uniqueId, $source->streamOrder);
        if ($manifest === null || $track === null) {
            return null;
        }

        return match ($track->kind) {
            EmbeddedTextTrackKind::Text => new SubtitleSourceFile($this->embeddedTextCache->trackPath($manifest, $track), false),
            EmbeddedTextTrackKind::Timing => self::imageFile($this->embeddedTextCache->imagePath($manifest, $track)),
            EmbeddedTextTrackKind::Unsupported => null,
        };
    }

    private function readExternal(SubtitleSource $source): SubtitlePreviewContent
    {
        $extension = strtolower(TempDirectoryNames::extensionOf($source->path));
        $isPgs = $extension === 'sup';
        if (!$isPgs && !CueListLoader::canRead($extension)) {
            return SubtitlePreviewContent::unreadable(self::unreadableReason($source));
        }

        $realPath = $this->subtitleFiles->locatePath($source->path, 'subtitlePreview');
        if ($realPath instanceof Response) {
            return SubtitlePreviewContent::failed(match ($realPath->getStatusCode()) {
                403 => 'The file is a link to a file outside every library, which the preview does not read.',
                503 => 'The storage holding the file is not reachable.',
                default => 'The file is no longer beside the video.',
            });
        }
        $fingerprint = $this->externalReader->fingerprint($realPath)->log($this->resultHandler, __METHOD__);
        if ($fingerprint->isFailure()) {
            return SubtitlePreviewContent::failed($fingerprint->isFileNotFoundFailure()
                ? 'The file is no longer beside the video.'
                : 'The storage holding the file is not reachable.');
        }
        $bytes = $fingerprint->getValue()->size;
        if ($bytes > SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES) {
            return SubtitlePreviewContent::unreadable('The file is larger than 16 MB, which the preview does not read.');
        }

        return $isPgs ? $this->readPgsFile($realPath, $source->path, $bytes) : $this->readTextFile($source, $realPath, $extension, $bytes);
    }

    private function readWaitingTrack(SubtitleSource $source): SubtitlePreviewContent
    {
        $extension = $source->format->sidecarExtension();
        $text = $this->trackText->read($source->path, (int) $source->stagedTrack, $extension)->log($this->resultHandler, __METHOD__);
        if ($text->isFailure()) {
            return SubtitlePreviewContent::failed(NameMark::fromStars('The track cannot be read out of the copy that waits in *Staged Files*.'));
        }
        $cues = $this->cueListLoader->fromText($text->getValue(), $extension, 'track.' . $extension)->log($this->resultHandler, __METHOD__);
        if ($cues->isFailure()) {
            return SubtitlePreviewContent::unreadable('The track does not read as ' . $source->format->label() . ' subtitles.');
        }

        return SubtitlePreviewContent::ready($cues->getValue(), null, null, strlen($text->getValue()));
    }

    private function readTextFile(SubtitleSource $source, string $realPath, string $extension, int $bytes): SubtitlePreviewContent
    {
        $contents = OpenedFile::contentsOf(WindowsLongPath::forPhp($realPath), true, SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES);
        if ($contents === false) {
            $this->logger->warning('Subtitle preview cannot read ' . LogText::path($source->path), LogChannel::SUBTITLE_PREVIEW);

            return SubtitlePreviewContent::failed('The file cannot be read.');
        }

        $normalized = $this->normalizer->normalizeWithReasons($contents, $source->fileName);
        $cues = $this->cueListLoader->fromText($normalized->text, $extension, $source->fileName)->log($this->resultHandler, __METHOD__);
        if ($cues->isFailure()) {
            return SubtitlePreviewContent::unreadable('The file does not read as ' . $source->format->label() . ' subtitles.');
        }

        return SubtitlePreviewContent::ready(
            $cues->getValue(),
            $source->path,
            null,
            $bytes,
            in_array(SubtitleChangeReason::EncodingConverted, $normalized->reasons, true) || in_array(SubtitleChangeReason::UnicodeDecoded, $normalized->reasons, true),
        );
    }

    private function readPgsFile(string $realPath, string $path, int $bytes): SubtitlePreviewContent
    {
        $file = OpenedFile::open(WindowsLongPath::forPhp($realPath), true);
        if (!$file instanceof OpenedFile) {
            $this->logger->warning('Subtitle preview cannot read ' . LogText::path($path), LogChannel::SUBTITLE_PREVIEW);

            return SubtitlePreviewContent::failed('The file cannot be read.');
        }
        if ($file->size > SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES) {
            fclose($file->handle);

            return SubtitlePreviewContent::unreadable('The file is larger than 16 MB, which the preview does not read.');
        }
        try {
            $timing = $this->pgsTimingReader->readOpen($file->handle, $realPath)->log($this->resultHandler, __METHOD__);
        } finally {
            fclose($file->handle);
        }
        if ($timing->isFailure()) {
            return SubtitlePreviewContent::unreadable('The file does not read as a PGS stream.');
        }

        $cues = [];
        foreach ($timing->getValue() as $position => [$start, $end]) {
            $cues[] = $this->cueFactory->create($position + 1, $start, $end, '');
        }

        return SubtitlePreviewContent::ready(new CueList($cues), null, $path, $bytes);
    }

    private function readEmbedded(LocatedSubtitleSource $located): SubtitlePreviewContent
    {
        $source = $located->source;
        $videoPath = $this->subtitleFiles->locate($source->videoId, 'subtitlePreview');
        if ($videoPath instanceof Response) {
            return SubtitlePreviewContent::failed('The video cannot be found on disk.');
        }

        $lookup = $this->embeddedTextCache->lookup($source->videoId, $videoPath);
        if ($lookup->state === EmbeddedTextState::Pending) {
            return SubtitlePreviewContent::pending();
        }
        if ($lookup->manifest === null) {
            return SubtitlePreviewContent::failed($lookup->reason);
        }

        $track = $lookup->manifest->findTrack($source->uniqueId, $source->streamOrder);
        if ($track === null) {
            $this->logger->notice('Subtitle preview found no track ' . $source->key() . ' in the extracted video', LogChannel::SUBTITLE_PREVIEW);

            return SubtitlePreviewContent::failed('The video no longer holds this track. Scan the video to refresh its tracks.');
        }
        if ($track->kind === EmbeddedTextTrackKind::Unsupported) {
            return SubtitlePreviewContent::unreadable(self::unreadableReason($source));
        }

        $path = $this->embeddedTextCache->trackPath($lookup->manifest, $track);
        $cues = $this->embeddedTextCueReader->read($track, $path)->log($this->resultHandler, __METHOD__);
        if ($cues->isFailure()) {
            return SubtitlePreviewContent::failed('The extracted track cannot be read.');
        }

        if ($track->kind === EmbeddedTextTrackKind::Timing) {
            $image = $this->embeddedTextCache->imagePath($lookup->manifest, $track);

            return SubtitlePreviewContent::ready($cues->getValue(), null, $image !== null && is_file(WindowsLongPath::forPhp($image)) ? $image : null, null);
        }

        return SubtitlePreviewContent::ready($cues->getValue(), $path, null, (int) @filesize(WindowsLongPath::forPhp($path)));
    }

    private static function imageFile(?string $path): ?SubtitleSourceFile
    {
        return $path !== null && is_file(WindowsLongPath::forPhp($path)) ? new SubtitleSourceFile($path, true) : null;
    }

    /** Why a format has no cues to show. */
    private static function unreadableReason(SubtitleSource $source): string
    {
        $label = $source->format->label();

        return $source->isImageBased()
            ? 'The preview cannot read ' . $label . ' subtitles, which are pictures.'
            : 'The preview cannot read ' . $label . ' subtitles.';
    }
}
