<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckRepository;

/**
 * Reads the name {@see SubtitleRequestName} words for the subtitle of a New Subtitles row, which
 * the toast of a failed request to the subtitle manager gives it.
 *
 * The end of the file name is what follows the video's name, as the row shows it. The video is
 * the file of the same media item in the same folder with the shortest name the subtitle's name
 * starts with, followed by a dot, so another subtitle of the video, whose name the subtitle's name
 * can also start with, is never taken for it.
 */
class SubtitleRequestNames
{
    public function __construct(
        private readonly SubtitleCheckRepository $listings,
        private readonly SubtitleDownloadRepository $repository,
        private readonly LanguageUtils $languages,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** The subtitle's name, or '' when its row cannot be read. */
    public function nameOf(int $newSubtitleId): string
    {
        $listings = $this->listings->listingsByIds([$newSubtitleId])->log($this->resultHandler, __METHOD__);
        $listing = $listings->isSuccess() ? ($listings->getValue()[0] ?? null) : null;
        if ($listing === null) {
            return '';
        }
        $language = ListWords::joined(array_map($this->languages->displayName(...), $listing->languages()));
        $beside = $this->repository->pathsBeside($newSubtitleId)->log($this->resultHandler, __METHOD__);

        return SubtitleRequestName::of($listing, $language, self::shownName($listing->fileName, dirname($listing->filePath), $beside->isSuccess() ? $beside->getValue() : []));
    }

    /**
     * The file name after the video's name, or the whole file name when no file beside it names it.
     *
     * @param list<string> $paths the other files of the subtitle's media item
     */
    private static function shownName(string $fileName, string $folder, array $paths): string
    {
        $video = '';
        foreach ($paths as $path) {
            $stem = SidecarFiles::stem(basename($path));
            if (dirname($path) === $folder && $stem !== '' && str_starts_with($fileName, $stem . '.')
                && ($video === '' || strlen($stem) < strlen($video))) {
                $video = $stem;
            }
        }

        return $video === '' ? $fileName : substr($fileName, strlen($video));
    }
}
