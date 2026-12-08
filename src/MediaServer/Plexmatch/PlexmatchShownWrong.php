<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlanner;
use App\MediaServer\EpisodeOrders\OrderServerFactory;
use App\MediaServer\EpisodeOrders\OrderTargetRepository;

/**
 * The files of a series Plex shows as the wrong episode or as no episode, each with the number at
 * which Plex's own listing of the order it shows the series in has the episode the file holds. A
 * line at that number tells Plex the file's episode where Plex lists it at another number than the
 * provider does, which no order Plex lists can fix.
 *
 * It asks Plex and its metadata service, which the decider does only for a series whose last sync
 * found such files.
 */
// Not final: the decider's tests double it.
class PlexmatchShownWrong
{
    public function __construct(
        private readonly OrderServerFactory $servers,
        private readonly OrderTargetRepository $targets,
        private readonly EpisodeOrderPlanner $planner,
    ) {}

    /**
     * The number of each such file, as `[season, number]`, by its path in the series folder. A file
     * two Plex servers would number differently gets none, because one line cannot hold both.
     *
     * @param list<PlexmatchPlace> $places
     * @return Result<array<string, array{int, int}>>
     */
    public function places(PlexmatchSeries $series, array $places): Result
    {
        $connections = [];
        foreach ($places as $place) {
            $connections[$place->connection->id] = $place->connection;
        }
        $found = [];
        $split = [];
        foreach ($connections as $connection) {
            $server = $this->servers->create($connection);
            $targets = $server === null ? null : $this->targets->targets($connection, [$series->id]);
            if ($targets !== null && $targets->isFailure()) {
                return $targets;
            }
            $target = $targets?->getValue()[0] ?? null;
            if ($server === null || $target === null) {
                continue;
            }
            $shows = $this->planner->shows($server, $target);
            $wrong = $shows->isFailure() ? $shows : $this->planner->shownWrongPlaces($server, $target, $shows->getValue());
            if ($wrong->isFailure()) {
                return $wrong;
            }
            foreach ($wrong->getValue() as $path => $place) {
                $below = PlexmatchSeriesRepository::below($series->titlePath, (string) $path);
                if ($below === '') {
                    continue;
                }
                $split[$below] = ($split[$below] ?? false) || (isset($found[$below]) && $found[$below] !== $place);
                $found[$below] = $place;
            }
        }

        return Result::successWithArray(array_diff_key($found, array_filter($split)), '', LogLevel::Debug);
    }
}
