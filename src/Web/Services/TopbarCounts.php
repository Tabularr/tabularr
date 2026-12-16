<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\ResultHandler;
use App\Tasks\Jobs\RunsDueNow;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedOutputRepository;
use App\Web\Config\AppDestination;
use App\Web\Config\Feature;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\MatchesFigures;

/**
 * The counts the layout draws in the top bar, so the bar is settled in the first response.
 *
 * Each is read when the layout renders, so a partial response costs nothing. A failed read is
 * logged and reads as zero, which hides the count until the next change refreshes it.
 *
 * An alert page whose feature is off is left out of the bar and of its Pages menu, so a person
 * who turned the feature off is not reminded of it, and its count is never read. Metadata Matches
 * is the one exception, because its areas of Episode Matching and Media Server Matching need a person
 * whether Match Titles by Name is on or off, so while matching is off it stays whenever something
 * waits. Its count is what waits in the area the overview suggests, and its name says which area
 * that is, as {@see MatchesOverview::waiting()} reads them, and its link opens the overview.
 */
final readonly class TopbarCounts
{
    public function __construct(
        private StagedOutputRepository $stagedOutputs,
        private TaskJobRepository      $jobs,
        private MatchesOverview        $matches,
        private NewSubtitlesPage       $newSubtitles,
        private FeatureSwitches        $features,
        private ResultHandler          $resultHandler,
    ) {}

    /** Files waiting for Accept or Reject. */
    public function stagedFiles(): int
    {
        $count = $this->stagedOutputs->countWaiting()->log($this->resultHandler, __METHOD__);

        return $count->isSuccess() ? $count->getValue() : 0;
    }

    /**
     * The alert pages the bar and its Pages menu show, each with its count and the address its
     * link opens, in the order {@see AppDestination::alertPages()} gives. A new alert page in
     * {@see AppDestination} adds its arm in {@see self::countOf()}. A Metadata Matches page hands
     * over the figures it read for itself, so the bar counts Metadata Matches from them.
     */
    public function alerts(?MatchesFigures $matchesFigures = null): TopbarAlerts
    {
        $pages = [];
        $counts = [];
        $links = [];
        $names = [];
        $watched = [];
        foreach (AppDestination::alertPages() as $page) {
            $feature = Feature::forPage($page);
            $on = $feature === null || $this->features->isOn($feature);
            if ($page === AppDestination::ReviewMatches) {
                $waiting = $this->matches->waiting($matchesFigures);
                $count = $waiting['count'];
                $watched[] = $page;
                if (!$on && $count === 0) {
                    continue;
                }
                $links[$page->pageId()] = AppLink::url($page);
                $names[$page->pageId()] = $waiting['name'];
            } elseif (!$on) {
                continue;
            } else {
                $count = $this->countOf($page);
                $links[$page->pageId()] = AppLink::url($page);
                $watched[] = $page;
            }
            $pages[] = $page;
            $counts[$page->pageId()] = $count;
        }

        return new TopbarAlerts($pages, $counts, $links, $watched, $names);
    }

    /** Subtitles waiting on New Subtitles, which is zero while List New Subtitles is off. */
    public function newSubtitles(): int
    {
        return $this->newSubtitles->topbarCount();
    }

    /**
     * Queued, starting and running tasks, without a queued run that waits for its start time,
     * because that run is not supposed to run yet, and when the first such run starts.
     */
    public function activeTasks(): RunsDueNow
    {
        $count = $this->jobs->countRunsDueNow()->log($this->resultHandler, __METHOD__);

        return $count->isSuccess() ? $count->getValue() : new RunsDueNow(0);
    }

    /** The number of things waiting in an alert page other than Metadata Matches, zero for a page that is not one. */
    private function countOf(AppDestination $page): int
    {
        return match ($page) {
            AppDestination::Staged => $this->stagedFiles(),
            AppDestination::NewSubtitles => $this->newSubtitles(),
            AppDestination::ReviewMatches => $this->matches->waiting()['count'],
            AppDestination::Tasks, AppDestination::Setup, AppDestination::Help => 0,
        };
    }
}
