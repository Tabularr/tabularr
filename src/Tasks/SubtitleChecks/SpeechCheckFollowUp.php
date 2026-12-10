<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleChecks;

use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReads;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRepository;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRequest;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckRow;
use App\Realtime\Mercure\Events\SpeechCheckedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;

/**
 * What follows the end of checks against the speech: the rows of New Subtitles they belong to
 * are read again, so their kinds of alert hold what the checks found and the open pages draw
 * them, each video's topic tells a Sync to Speech step that waits that the check ended, and the
 * timing comparisons that used a checked track as their reference are made again, so a track
 * whose timing is off the speech is not what a new subtitle is measured against. A subtitle from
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
            if ($subject->isTrack()) {
                $this->comparisons->deleteWithReference($subject->videoId, 'track:' . SubtitleComparisonRequest::trackKeyOf($subject->uniqueId, $subject->streamOrder ?? -1))
                    ->log($this->resultHandler, __METHOD__);
            }
        }
        if ($rowIds !== []) {
            $listings = $this->checks->listingsByIds(array_keys($rowIds))->log($this->resultHandler, __METHOD__);
            if ($listings->isSuccess()) {
                $pending = $this->reads->readRows($listings->getValue());
                $this->notifier->subtitlesRead(array_values(array_diff(array_keys($rowIds), $pending)));
                $byId = [];
                foreach ($listings->getValue() as $listing) {
                    $byId[$listing->id] = $listing;
                }
                $this->bazarr->after($settled, $byId);
            }
        }
        foreach (array_keys($videos) as $videoId) {
            $this->publisher->publishEvent(MercureTopics::speechChecks($videoId), new SpeechCheckedEvent($videoId))->log($this->resultHandler, __METHOD__);
        }
    }
}
