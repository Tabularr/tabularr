<?php

declare(strict_types=1);

namespace App\MediaInfo\Services;

use App\Core\Files\FileTypeService;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MusicTagIdentityRefiner;
use App\Library\Identity\PeopleCreditRouter;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\ScanOwedTitleReads;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaProcessing\Subtitles\Checks\EmbeddedTrackChecks;

/**
 * What follows a MediaInfo read outside a library scan, for the files Read Missing MediaInfo
 * read, so a file it reads ends as the scan's own MediaInfo step leaves one.
 *
 * The scan's step does five things after it reads a file, in `ScanEnrichmentRunner`: it places
 * a song on its album from its tags, routes the people its tags credit, merges the music titles
 * whose files gained tags, enters their titles in its changed-title ledger, so the media managers
 * and the media servers read them in that scan, and lists on the New Subtitles page the subtitle
 * tracks of a video an earlier scan owed a listing. A scan leaves a file for Read Missing
 * MediaInfo when its read failed and while Read MediaInfo in Library Scans is off, so without
 * this step a song it read would keep the album its folder named, no source would read the album
 * its tags name until a Scan & Update, and an owed video would never be listed. A task has no
 * ledger, so it owes the next Library Scan over those titles their read, see
 * {@see ScanOwedTitleReads}.
 *
 * Every step is idempotent: a file already placed, routed, or listed costs a lookup and
 * changes nothing, so a file whose MediaInfo the run only refreshed is safe to hand in too.
 */
class MediaInfoReadFollowUp
{
    public function __construct(
        private readonly MusicTagIdentityRefiner $musicTagIdentityRefiner,
        private readonly PeopleCreditRouter $peopleCreditRouter,
        private readonly MetadataMergeService $metadataMergeService,
        private readonly MediaInfoRepository $mediainfoRepository,
        private readonly EmbeddedTrackChecks $embeddedTrackChecks,
        private readonly ResultHandler $resultHandler,
        private readonly ScanOwedTitleReads $owedTitleReads,
    ) {}

    /**
     * Finishes the files whose MediaInfo was just written, in the order the scan's step does:
     * the albums first, because the people router reads only files placed on an entry, the merge
     * after both, and then the read the music titles are owed.
     *
     * @param list<int> $mediaFileIds
     */
    public function filesRead(array $mediaFileIds): void
    {
        if ($mediaFileIds === []) {
            return;
        }
        $this->musicTagIdentityRefiner->refineFiles($mediaFileIds)->log($this->resultHandler, __METHOD__);
        $this->peopleCreditRouter->routeForFiles($mediaFileIds)->log($this->resultHandler, __METHOD__);
        $musicTitleIds = $this->musicTagIdentityRefiner->titleIdsForFiles($mediaFileIds);
        if ($musicTitleIds !== []) {
            $this->metadataMergeService->mergeTitles($musicTitleIds)->log($this->resultHandler, __METHOD__);
            $this->owedTitleReads->owe($musicTitleIds, FileTypeService::CATEGORY_AUDIO);
        }
        $this->listOwedSubtitleTracks($mediaFileIds);
    }

    /**
     * Lists the subtitle tracks of each video among these whose listing a scan owed. A video
     * whose MediaInfo is still missing is owed again, as the scan does for a read that failed.
     *
     * @param list<int> $mediaFileIds
     */
    private function listOwedSubtitleTracks(array $mediaFileIds): void
    {
        if (!$this->embeddedTrackChecks->listsArrivingTracks()) {
            return;
        }
        $owed = $this->embeddedTrackChecks->takeOwedListings($mediaFileIds)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            return;
        }
        $unread = [];
        foreach ($owed->getValue() as $mediaFileId => $added) {
            $record = $this->mediainfoRepository->findRecordByMediaFileId($mediaFileId)->log($this->resultHandler, __METHOD__);
            if ($record->isFailure() || $record->getValue() === null) {
                $unread[] = $mediaFileId;
                continue;
            }
            if ($record->getValue()->textTracks !== []) {
                $this->embeddedTrackChecks->videoFound($mediaFileId, $record->getValue()->textTracks, $added)->log($this->resultHandler, __METHOD__);
            }
        }
        $this->embeddedTrackChecks->oweListing($unread, $owed->getValue())->log($this->resultHandler, __METHOD__);
    }
}
