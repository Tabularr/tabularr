<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleChecks;

use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReads;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRepository;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckRow;
use App\Realtime\Mercure\Events\SpeechCheckedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;

/**
 * What follows the end of checks against the speech: the timing comparisons of each checked
 * video's subtitles are made again, because a track inside the video is a reference only once a
 * check found it in sync, so one the check found in sync may now be the reference of the others and
 * one it found off no longer is. Every row of New Subtitles of those videos is read again, so its kinds of
 * alert hold what the checks found and the open pages draw them, and each video's topic tells a
 * Sync to Audio step that waits that the check ended. Reading a track's row again also reads the
 * text the check extracted from its video, so the cleaner and the checks of its text run on it
 * with no second read of the video. A subtitle from
 * Bazarr whose check found a change is synced when the setting allows, by {@see BazarrSpeechSync}.
 */
final readonly class SpeechCheckFollowUp
{
    public function __construct(
        private SubtitleChecks $checks,
        private NewSubtitleReads $reads,
        private NewSubtitlesNotifier $notifier,
        private SubtitleComparisonRepository $comparisons,
        private MercurePublisher $publisher,
        private ResultHandler $resultHandler,
        private BazarrSpeechSync $bazarr,
    ) {}

    /** @param list<SpeechCheckRow> $settled */
    public function after(array $settled): void
    {
        if ($settled === []) {
            return;
        }
        $rowIds = [];
        $videos = [];
        foreach ($settled as $row) {
            $subject = $row->subject;
            if ($subject->newSubtitleId !== null) {
                $rowIds[$subject->newSubtitleId] = true;
            }
            $videos[$subject->videoId] = true;
        }
        foreach (array_keys($videos) as $videoId) {
            $this->comparisons->deleteOfVideo($videoId)->log($this->resultHandler, __METHOD__);
        }
        $listings = $this->checks->listingsOfVideos(array_keys($videos))->log($this->resultHandler, __METHOD__);
        if ($listings->isSuccess() && $listings->getValue() !== []) {
            $read = [];
            $byId = [];
            foreach ($listings->getValue() as $listing) {
                $read[] = $listing->id;
                $byId[$listing->id] = $listing;
            }
            $pending = $this->reads->readRows($listings->getValue());
            $this->notifier->subtitlesRead(array_values(array_diff($read, $pending)), checked: true);
            $this->bazarr->after($settled, array_intersect_key($byId, $rowIds));
        }
        foreach (array_keys($videos) as $videoId) {
            $this->publisher->publishEvent(MercureTopics::speechChecks($videoId), new SpeechCheckedEvent($videoId))->log($this->resultHandler, __METHOD__);
        }
    }
}
