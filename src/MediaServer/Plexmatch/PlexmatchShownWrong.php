<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\EpisodeGuard\HeldEpisodeRepository;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlanner;
use App\MediaServer\EpisodeOrders\OrderServerFactory;
use App\MediaServer\EpisodeOrders\OrderTargetRepository;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ShownAs;
use App\MediaServer\EpisodeOrders\ShowOrder;

/**
 * The files of a series Plex shows as the wrong episode or as no episode, each with the number at
 * which Plex lists the episode the file holds in the order it shows the series in. A line at that
 * number tells Plex the file's episode where Plex lists it at another number than the provider
 * does, which no order Plex lists changes.
 *
 * It plans from what the last sync of each Plex server stored: the number at which Plex lists each
 * file and the episode it shows there, which tells where Plex lists the episode another file holds,
 * and the files the wrong episode guard marks. So a run asks Plex nothing more than how it shows the
 * series now. In two cases it reads Plex's own listing of the order, through Plex and its metadata
 * service: where the order Plex shows the series in now differs from the order the sync stored, as
 * right after a change Tabularr has not read back yet, and where the stored rows place fewer files than
 * Plex shows wrong. No file shows the episode of such a file, as of the second of two files Plex plays as
 * versions of one episode, so the sync stored no number of it. Where that read fails, the files the
 * stored rows place still get their lines.
 */
// Not final: the decider's tests double it.
class PlexmatchShownWrong
{
    public function __construct(
        private readonly OrderServerFactory $servers,
        private readonly OrderTargetRepository $targets,
        private readonly EpisodeOrderPlanner $planner,
        private readonly PlexmatchSeriesRepository $series,
        private readonly HeldEpisodeRepository $held,
    ) {}

    /**
     * The number of each such file, as `[season, number]`, by its path in the series folder. A file
     * two Plex servers would number differently gets null, because one line cannot hold both, and so
     * does a file whose episode Plex lists at no number or at several.
     *
     * @param list<PlexmatchPlace> $places
     * @return Result<array<string, array{int, int}|null>>
     */
    public function places(PlexmatchSeries $series, array $places): Result
    {
        $connections = [];
        foreach ($places as $place) {
            $connections[$place->connection->id] ??= $place;
        }
        $found = [];
        $split = [];
        foreach ($connections as $place) {
            $stored = $this->stored($series, $place);
            $wrong = $stored ?? $this->read($series, $place);
            if ($wrong->isFailure()) {
                return $wrong;
            }
            if ($stored !== null && count(array_filter($wrong->getValue())) < ($series->shownWrong[$place->connection->id] ?? 0)) {
                $listed = $this->read($series, $place);
                $wrong = $listed->isSuccess() ? $listed : $wrong;
            }
            foreach ($wrong->getValue() as $path => $at) {
                $below = PlexmatchSeriesRepository::below($series->titlePath, (string) $path);
                if ($below === '') {
                    continue;
                }
                $split[$below] = ($split[$below] ?? false) || ($at !== null && isset($found[$below]) && $found[$below] !== $at);
                $found[$below] = $at ?? $found[$below] ?? null;
            }
        }

        return Result::successWithArray(array_replace($found, array_fill_keys(array_keys(array_filter($split)), null)), '', LogLevel::Debug);
    }

    /**
     * The places of the files one Plex server shows wrong, from what its last sync stored, by each
     * file's path on this machine. It is null when the sync stored the series in another order than
     * the one the server shows it in now, because the stored numbers then say nothing about it.
     *
     * @return ?Result<array<string, array{int, int}|null>>
     */
    private function stored(PlexmatchSeries $series, PlexmatchPlace $place): ?Result
    {
        $listed = $this->series->listedOn($series->id, $place->connection->id);
        if ($listed->isFailure()) {
            return $listed;
        }
        ['order' => $order, 'episodes' => $episodes] = $listed->getValue();
        if ($order === '' || (ShowOrder::LIBRARY_ORDERS[$order] ?? $order) !== (ShowOrder::LIBRARY_ORDERS[$place->order] ?? $place->order)) {
            return null;
        }
        $listing = [];
        $wrong = [];
        foreach ($episodes as $episode) {
            $listing[$episode['remoteId']] ??= new ServerEpisode($episode['remoteId'], $episode['season'], $episode['number'], $episode['guid'], $episode['title'], $episode['date'], $episode['ids']);
            if ($episode['wrong']) {
                $wrong[] = $episode['path'];
            }
        }
        $held = $wrong === [] ? Result::successWithArray([], '', LogLevel::Debug) : $this->held->atPaths(array_values(array_unique($wrong)));
        if ($held->isFailure()) {
            return $held;
        }
        $places = [];
        foreach (array_unique($wrong) as $path) {
            $places[$path] = null;
            $holds = $held->getValue()[$path] ?? [];
            $at = [];
            foreach (count($holds) === 1 ? $listing : [] as $listed) {
                if (ShownAs::of($holds[0], $listed) === ShownAs::Right) {
                    $at[$listed->code()] = [$listed->season, $listed->number];
                }
            }
            if (count($at) === 1) {
                $places[$path] = array_values($at)[0];
            }
        }

        return Result::successWithArray($places, '', LogLevel::Debug);
    }

    /**
     * The places of the files one Plex server shows wrong, from Plex's own listing of the order it
     * shows the series in now, by each file's path on this machine.
     *
     * @return Result<array<string, array{int, int}|null>>
     */
    private function read(PlexmatchSeries $series, PlexmatchPlace $place): Result
    {
        $server = $this->servers->create($place->connection);
        $targets = $server === null ? null : $this->targets->targets($place->connection, [$series->id]);
        if ($targets !== null && $targets->isFailure()) {
            return $targets;
        }
        $target = $targets?->getValue()[0] ?? null;
        if ($server === null || $target === null) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $shows = $this->planner->shows($server, $target);

        return $shows->isFailure() ? $shows : $this->planner->shownWrongPlaces($server, $target, $shows->getValue());
    }
}
