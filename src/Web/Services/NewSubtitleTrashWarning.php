<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRepository;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerOffer;
use App\Web\Repositories\NewSubtitleDetailsRepository;

/**
 * How many of the files the Delete dialog deletes are subtitles a subtitle manager such as Bazarr
 * downloaded, for the warning that deleting such a subtitle in Tabularr alone leaves it wanted in
 * the subtitle manager.
 *
 * A file counts when its New Subtitles row offers Delete and Blacklist, as
 * {@see SubtitleManagerOffer::offersReject()} decides for the row and the strip of Edit Subtitles,
 * because that is what the warning tells a person to use instead: a waiting subtitle file that
 * Bazarr's trigger listed or whose download record a subtitle manager's history holds, and that
 * nobody uploaded in the subtitle manager.
 */
readonly class NewSubtitleTrashWarning
{
    public function __construct(
        private NewSubtitleDetailsRepository $details,
        private NewSubtitlesStore $store,
        private SubtitleDownloadRepository $downloads,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * How many of these `media_files` ids are subtitles whose New Subtitles row offers Delete and
     * Blacklist. A read that fails is logged and counts none, so the dialog draws without the
     * warning rather than failing.
     *
     * @param list<int> $fileIds
     */
    public function managerDownloads(array $fileIds): int
    {
        $ids = $this->details->rowIdsOfFiles($fileIds)->log($this->resultHandler, __METHOD__);
        if ($ids->isFailure() || $ids->getValue() === []) {
            return 0;
        }
        $listings = $this->store->listingsByIds($ids->getValue())->log($this->resultHandler, __METHOD__);
        $records = $this->downloads->knownOfRows($ids->getValue())->log($this->resultHandler, __METHOD__);
        if ($listings->isFailure()) {
            return 0;
        }
        $held = $records->isSuccess() ? $records->getValue() : [];
        $files = [];
        foreach ($listings->getValue() as $listing) {
            if (SubtitleManagerOffer::offersReject($listing, $held[$listing->id] ?? null)) {
                $files[$listing->mediaFileId] = true;
            }
        }

        return count($files);
    }
}
