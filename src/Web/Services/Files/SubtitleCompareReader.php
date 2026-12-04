<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\Diff\SubtitleCompareDiff;

/**
 * Reads two versions of a sidecar subtitle and draws what changed between them.
 *
 * A replaced version is read from the copy the trash keeps and a live one from its library
 * path, both through {@see PlayableFileLocator}, the authority every preview uses. A compare
 * therefore reads no file a preview could not. Subtitle tracks inside a container are not read.
 */
final class SubtitleCompareReader
{
    public function __construct(
        private readonly MediaFileRepository $mediaFiles,
        private readonly PlayableFileLocator $locator,
        private readonly CueListLoader $cueLoader,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** Whether a file with this extension is a subtitle the compare reads. */
    public static function reads(string $extension): bool
    {
        return CueListLoader::canRead($extension);
    }

    /** @return Result<CueDiff> */
    public function compareVersions(int $beforeId, int $afterId): Result
    {
        $before = $this->read($beforeId, 'Before');
        if ($before->isFailure()) {
            return $before;
        }
        $after = $this->read($afterId, 'After');
        if ($after->isFailure()) {
            return $after;
        }

        return Result::successWithObject(SubtitleCompareDiff::build($before->getValue(), $after->getValue()));
    }

    /**
     * The diff of two texts of one subtitle held in memory, as /staged holds an original and
     * the output that would replace it.
     *
     * @return Result<CueDiff>
     */
    public function compareTexts(string $before, string $after, string $extension): Result
    {
        $beforeCues = $this->cueLoader->fromText($before, $extension, 'original')->log($this->resultHandler, __METHOD__);
        if ($beforeCues->isFailure()) {
            return $beforeCues;
        }
        $afterCues = $this->cueLoader->fromText($after, $extension, 'output')->log($this->resultHandler, __METHOD__);
        if ($afterCues->isFailure()) {
            return $afterCues;
        }

        return Result::successWithObject(SubtitleCompareDiff::build($beforeCues->getValue(), $afterCues->getValue()));
    }

    /**
     * The diff of a subtitle's text held in memory, as it was before a change, and the subtitle
     * file as it is now, as a subtitle manager's sync rewrote it in place.
     *
     * @return Result<CueDiff>
     */
    public function compareTextWithFile(string $before, string $extension, string $path): Result
    {
        $beforeCues = $this->cueLoader->fromText($before, $extension, 'before')->log($this->resultHandler, __METHOD__);
        if ($beforeCues->isFailure()) {
            return $beforeCues;
        }
        $afterCues = $this->cueLoader->fromPath($path)->log($this->resultHandler, __METHOD__);
        if ($afterCues->isFailure()) {
            return $afterCues;
        }

        return Result::successWithObject(SubtitleCompareDiff::build($beforeCues->getValue(), $afterCues->getValue()));
    }

    /** @return Result<CueList> */
    private function read(int $mediaFileId, string $side): Result
    {
        $read = $this->mediaFiles->findFileById($mediaFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $file = $read->getValue();
        if ($file === null) {
            return Result::fileNotFoundFailure('The ' . $side . ' version is not in the library database.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (!self::reads($file->fileExtension)) {
            return Result::invalidFileExtensionFailure('The ' . $side . ' version is not a subtitle file the compare can read.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $path = $this->locator->locateFile($file, '[SubtitleCompareReader] ' . $side);
        if (!is_string($path)) {
            return Result::fileNotFoundFailure($file->deletedAt !== null
                ? 'The ' . $side . ' version is no longer in the trash, so it cannot be compared.'
                : 'The ' . $side . ' version cannot be read on disk.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $this->cueLoader->fromPath($path)->log($this->resultHandler, __METHOD__);
    }
}
