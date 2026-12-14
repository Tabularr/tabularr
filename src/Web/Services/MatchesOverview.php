<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionNeed;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Core\Database\Changes\SharedCountSource;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\MediaServerShowOrdersRegistry;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderGroupSnapshot;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesFigures;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesOverviewModel;
use App\Web\Presenters\ReviewMatchesQuery;

/**
 * The Metadata Matches overview, the Matches list, and the top bar's Matches link, all from what
 * {@see ProviderMatchReview}, {@see EpisodeOrderReview}, {@see WrongEpisodeReview}, and
 * {@see CompareProviders} count. Nothing in Compare Providers waits for the person, so the top bar
 * never counts it.
 *
 * Every Metadata Matches page reads the figures once, for its list, its page, and the top bar,
 * which it hands them to through the layout. Any other page's top bar reads only
 * {@see self::waiting()}, which counts the areas in their order and stops at the first that has
 * something waiting, and reads only the counts that can wait: the few counts of Title Matching, the stored
 * groups of Episode Matching, and Media Server Matching. Compare Providers waits for nothing, and the counts
 * of the titles that need nothing are drawn only on the overview, so the top bar reads neither.
 *
 * Every count it reads is stored once for every worker in
 * {@see \App\Core\Database\Changes\SharedCounts}, so a newly started worker reads the stored
 * counts rather than counting them again, and the process that wrote a table a count reads counts it
 * again before it finishes, through {@see refreshSharedCounts()}.
 */
class MatchesOverview implements SharedCountSource
{
    public function __construct(
        private readonly ProviderMatchReview $titles,
        private readonly EpisodeOrderReview $orders,
        private readonly WrongEpisodeReview $wrong,
        private readonly CompareProviders $compare,
        private readonly ResultHandler $resultHandler,
        private readonly ConnectionRegistry $connections,
        private readonly MediaServerShowOrdersRegistry $showOrders,
        private readonly ProviderAvailability $providerAvailability,
    ) {}

    /**
     * Every count the overview and the Matches list draw.
     *
     * @return Result<MatchesFigures>
     */
    public function figures(): Result
    {
        $titles = $this->titles->titleFigures();
        if ($titles->isFailure()) {
            return $titles;
        }
        $episodes = $this->episodes(whatWasSet: true);
        if ($episodes->isFailure()) {
            return $episodes;
        }
        ['on' => $episodesOn, 'groups' => $groups, 'servers' => $s] = $episodes->getValue();
        $compare = $this->compare->figures();
        if ($compare->isFailure()) {
            return $compare;
        }
        $hiddenFiles = $this->wrong->hiddenCount();
        if ($hiddenFiles->isFailure()) {
            return $hiddenFiles;
        }
        $t = $titles->getValue();

        return Result::successWithObject(new MatchesFigures(
            matchingOn: $this->titles->matchingIsOn(),
            episodesOn: $episodesOn,
            serversOn: $s['servers'] !== [],
            serversConnected: $this->serversConnected(),
            toDecide: $t['toDecide'],
            notFound: $t['notFound'],
            moved: $t['moved'],
            hidden: $t['hidden'] + $hiddenFiles->getValue(),
            missing: $t['missing'],
            titles: $t['titles'],
            lacking: $t['lacking'],
            orderGroups: $groups,
            serverGroups: $s['groups'],
            wrongFiles: $s['files'],
            servers: $s['servers'],
            compare: $compare->getValue(),
            matched: $t['matched'],
            yours: $t['yours'],
            tmdbOn: $this->titles->tmdbIsUsable(),
            plexConnected: $this->plexConnected(),
            serversNeeded: $this->providerAvailability->unmetSentence(ConnectionNeed::server()),
        ), 'Metadata Matches counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Reads every count the overview, the Matches list, and the top bar read, so
     * {@see \App\Core\Database\Changes\SharedCountRefresher} counts each one a write left stale
     * again and stores it for every worker.
     */
    #[\Override]
    public function refreshSharedCounts(): void
    {
        $this->figures()->log($this->resultHandler, __METHOD__);
        $this->waitingModel();
    }

    /** The overview drawn from the figures, or null when they cannot be read. */
    public function model(): ?MatchesOverviewModel
    {
        $figures = $this->figures()->log($this->resultHandler, __METHOD__);

        return $figures->isSuccess() ? MatchesOverviewModel::of($figures->getValue()) : null;
    }

    /**
     * The figures, the overview, and the Matches list with the page on screen marked, or null
     * when the figures cannot be read.
     *
     * @return array{figures: MatchesFigures, overview: MatchesOverviewModel, menu: MatchesMenu}|null
     */
    public function page(?ReviewMatchesQuery $query): ?array
    {
        $figures = $this->figures()->log($this->resultHandler, __METHOD__);
        if ($figures->isFailure()) {
            return null;
        }
        $overview = MatchesOverviewModel::of($figures->getValue());

        return ['figures' => $figures->getValue(), 'overview' => $overview, 'menu' => MatchesMenu::of($figures->getValue(), $overview, $query)];
    }

    /**
     * The top bar's count, which is what waits in the Suggested area, and its name and tooltip.
     * A Metadata Matches page hands over the figures it read, so the bar reads nothing more. A
     * count that cannot be read counts 0.
     *
     * @return array{count: int, name: string}
     */
    public function waiting(?MatchesFigures $figures = null): array
    {
        $model = $figures === null ? $this->waitingModel() : MatchesOverviewModel::of($figures);

        return $model === null
            ? ['count' => 0, 'name' => MatchesOverviewModel::of(new MatchesFigures())->topbarName()]
            : ['count' => $model->topbarCount(), 'name' => $model->topbarName()];
    }

    /**
     * The overview drawn from the counts that can wait, which give the same Suggested area and top
     * bar count as the whole figures, or null when they cannot be read.
     */
    private function waitingModel(): ?MatchesOverviewModel
    {
        // Titles comes first, so while something waits there its few counts settle the bar.
        $titles = $this->titles->titleFigures(full: false)->log($this->resultHandler, __METHOD__);
        if ($titles->isFailure()) {
            return null;
        }
        $t = $titles->getValue();
        $figures = new MatchesFigures(
            matchingOn: $this->titles->matchingIsOn(),
            toDecide: $t['toDecide'],
            notFound: $t['notFound'],
            moved: $t['moved'],
            missing: $t['missing'],
        );
        $model = MatchesOverviewModel::of($figures);
        if ($model->step(MatchesArea::Titles)->waiting() > 0) {
            return $model;
        }
        $episodes = $this->episodes(whatWasSet: false)->log($this->resultHandler, __METHOD__);
        if ($episodes->isFailure()) {
            return null;
        }
        ['on' => $episodesOn, 'groups' => $groups, 'servers' => $s] = $episodes->getValue();

        return MatchesOverviewModel::of(new MatchesFigures(
            matchingOn: $figures->matchingOn,
            episodesOn: $episodesOn,
            serversOn: $s['servers'] !== [],
            serversConnected: $this->serversConnected(),
            toDecide: $figures->toDecide,
            notFound: $figures->notFound,
            moved: $figures->moved,
            missing: $figures->missing,
            orderGroups: $groups,
            serverGroups: $s['groups'],
            wrongFiles: $s['files'],
            servers: $s['servers'],
            serversNeeded: $figures->serversNeeded,
        ));
    }

    /**
     * Whether a Plex connection is turned on, read or not, which the overview's line about moving
     * Plex libraries needs. Plex is the media server whose shows follow the order set on them rather
     * than the numbers of their files, so its type is the one {@see MediaServerShowOrdersRegistry}
     * holds that does not number episodes by file.
     */
    private function plexConnected(): bool
    {
        $types = array_values(array_filter($this->showOrders->types(), fn(string $type): bool => $this->showOrders->forType($type)?->numbersEpisodesByFile() === false));

        return array_any($this->connections->getEnabledConnections(), static fn(Connection $connection): bool => in_array($connection->type, $types, true));
    }

    /**
     * How many media server connections are turned on, such as Plex, Jellyfin, and Emby, whether or
     * not Tabularr has read their series yet. It reads the connections Tabularr keeps in memory, so it
     * asks no server.
     */
    private function serversConnected(): int
    {
        return count(array_filter(
            $this->connections->getEnabledConnections(),
            static fn(Connection $connection): bool => ConnectionRole::forType($connection->type) === ConnectionRole::MediaServer,
        ));
    }

    /**
     * Whether Episodes is on, how many series each of its groups holds, and the counts of
     * Media Server Matching, all from one read of the stored groups. Without what was set, the
     * groups leave out Set by You and Set in Media Servers, which the top bar never counts.
     *
     * @return Result<array{on: bool, groups: array<string, int>, servers: array{groups: array<string, int>, files: int, servers: list<array{name: string, shown: int, wrong: int}>}}>
     */
    private function episodes(bool $whatWasSet): Result
    {
        $on = $this->orders->available();
        $snapshot = $on ? $this->orders->snapshot() : Result::successWithObject(new EpisodeOrderGroupSnapshot());
        if ($snapshot->isFailure()) {
            return $snapshot;
        }
        $groups = $on ? $this->orders->counts($snapshot->getValue(), $whatWasSet) : Result::successWithArray([]);
        if ($groups->isFailure()) {
            return $groups;
        }
        $servers = $this->servers();
        if ($servers->isFailure()) {
            return $servers;
        }

        return Result::successWithArray(['on' => $on, 'groups' => $groups->getValue(), 'servers' => $servers->getValue()], 'Episodes counted.', LogLevel::Debug);
    }

    /**
     * How many series each half of Media Server: No Match holds, how many files the media servers
     * show as the wrong episode or as none in all, each server's file once for that server, as the
     * total of their episodes counts them, and each media server with its counts.
     *
     * @return Result<array{groups: array<string, int>, files: int, servers: list<array{name: string, shown: int, wrong: int}>}>
     */
    private function servers(): Result
    {
        $servers = $this->wrong->servers();
        if ($servers->isFailure()) {
            return $servers;
        }
        $split = $this->orders->serverGroups($this->wrong->kinds());
        if ($split->isFailure()) {
            return $split;
        }
        $groups = [EpisodeOrderGroup::Switch->value => 0, EpisodeOrderGroup::Needs->value => 0];
        foreach ($split->getValue() as $group) {
            $groups[$group] = ($groups[$group] ?? 0) + 1;
        }

        return Result::successWithArray([
            'groups'  => $groups,
            'files'   => array_sum(array_column($servers->getValue(), 'wrong')),
            'servers' => array_map(static fn(array $server): array => ['name' => $server['name'], 'shown' => $server['shown'], 'wrong' => $server['wrong']], $servers->getValue()),
        ], 'Media servers counted.', LogLevel::Debug);
    }
}
