<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Config\Model\PathMapper;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SentenceEnd;
use App\Core\Utils\SettingsPath;
use App\Library\EpisodeGuard\HeldEpisode;
use App\Library\EpisodeGuard\HeldEpisodeRepository;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFetch;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * Says what a change of a series' order does on its media server, from what the server and its
 * metadata service answer now. It changes nothing on the server, and keeps the orders the server
 * offers for the series, so Metadata Matches lists what the dialogs list.
 */
final class EpisodeOrderPlanner
{
    /** Why Undo leaves a series whose order the app set on another server than the connection reaches now. */
    public const string ELSEWHERE = 'Tabularr set its order on another media server than the one at this address now, as the server\'s own ID says. Undo works once that server answers here again. When it will not come back, Forget Earlier Server in ' . SettingsPath::Connections->value . ' forgets the change.';

    public function __construct(
        private readonly HeldEpisodeRepository $held,
        private readonly OrderTargetRepository $targets,
        private readonly ResultHandler $resultHandler,
        private readonly EpisodeOrderFetch $providerOrders,
    ) {}

    /**
     * The series in every library of the server, its items in the app's libraries first. A series
     * the server no longer holds, matched to nothing, holds as two shows, or now matches to another
     * show than the one its last read stored is refused, so no order is set on another show.
     *
     * @return Result<non-empty-list<ServerShow>>
     */
    public function shows(OrderServer $server, OrderTarget $target): Result
    {
        $read = $server->orders->shows($server->connection, $server->baseUrl, $target->remoteIds);
        if ($read->isFailure()) {
            return $read;
        }
        $shows = $read->getValue();
        $label = $server->name();
        if ($shows === []) {
            return self::refused($label . ' no longer holds the item Tabularr last read for this series. Set the order again after the next sync of ' . $label . '.');
        }
        if (array_any($shows, static fn(ServerShow $show): bool => !$show->matched())) {
            return self::refused($label . ' matched this series to nothing, so it has no order to set.');
        }
        // An item a person matched to another show since the last read would take that show's
        // order, and the change would be kept under that show, where no Undo of this series finds it.
        if (array_any($shows, static fn(ServerShow $show): bool => !$target->stillHolds($show))) {
            return self::refused(self::movedAway($label, $server->connection->type));
        }
        // A list that is not kept only leaves Metadata Matches as it was, so reading goes on.
        $this->targets->storeOffered($server->connection, $shows)->log($this->resultHandler, __METHOD__);
        if (count(array_unique(array_map(static fn(ServerShow $show): string => $show->guid, $shows))) > 1) {
            return self::refused($label . ' holds this series as two different shows.');
        }

        return Result::successWithArray($shows, '', LogLevel::Debug);
    }

    /**
     * The order a wish means for a series, '' for the library's, or on Jellyfin and Emby for the
     * server's Aired order. A failure says why it has none.
     *
     * @param non-empty-list<ServerShow> $shows
     * @param string $serverLabel The connection's own name, such as Living Room Plex, which a refusal names.
     * @return Result<string>
     */
    public function resolve(OrderTarget $target, array $shows, OrderWish $wish, ?OrderChange $change, bool $elsewhere, string $serverLabel): Result
    {
        $show = $shows[0];
        $best = $wish->kind === OrderWishKind::Best ? self::bestId($target, $show) : null;
        $orderId = match ($wish->kind) {
            OrderWishKind::Order   => $wish->orderId,
            OrderWishKind::Library => '',
            OrderWishKind::Best    => $best ?? '',
            OrderWishKind::Pin     => $show->libraryOrderId,
            OrderWishKind::Undo    => $change->orderBefore ?? '',
            OrderWishKind::Now     => $show->orderId,
        };
        $problem = match (true) {
            $wish->kind === OrderWishKind::Best && $target->bestOrder === ''                 => self::noneCounted($target, $serverLabel),
            $wish->kind === OrderWishKind::Best && $best === null                            => $serverLabel . ' does not offer the ' . $target->provider()->label() . ' order that fits this series best.',
            $wish->kind === OrderWishKind::Pin                                               => self::whyNotPinned($shows),
            $wish->kind === OrderWishKind::Undo && $change === null && $elsewhere            => self::ELSEWHERE,
            $wish->kind === OrderWishKind::Undo && $change === null                          => 'Tabularr set no order for this series.',
            $wish->kind === OrderWishKind::Undo && $show->orderId !== $change?->orderAfter   => 'Changed in ' . $serverLabel . ' since.',
            default                                                                          => '',
        };
        if ($problem !== '') {
            return self::refused($problem);
        }

        return array_all($shows, static fn(ServerShow $of): bool => $of->offers($orderId))
            ? Result::successWithString($orderId, '', LogLevel::Debug)
            : self::refused($serverLabel . ' no longer lists this order.');
    }

    /**
     * What setting the order does to each file in every library. On a server that numbers each
     * episode by its file, Jellyfin and Emby, the episode at each number comes from the provider's
     * order, and `$fresh` fetches that order from the provider first, so the plan counts from what
     * the provider lists now rather than from a copy Tabularr fetched earlier, which can be old or
     * hold a part of the order. The dialog's read of the server and a run ask for it, and a plan
     * drawn from what the dialog kept does not, because a page that shows it asks no provider. An
     * order the provider did not give again tells no file's place, which the plan says.
     *
     * @param non-empty-list<ServerShow> $shows
     * @return Result<EpisodeOrderPlan>
     */
    public function plan(OrderServer $server, OrderTarget $target, array $shows, string $orderId, bool $fresh = false): Result
    {
        $byFile = array_any($shows, static fn(ServerShow $show): bool => $show->numbersByFile);
        $notFetched = '';
        $failedFrom = '';
        $readsFromKnown = true;
        if ($fresh && $byFile) {
            $fetched = $this->fetchOrders($server, $target);
            if ($fetched->isFailure()) {
                return $fetched;
            }
            [$failedFrom, $notFetched, $readsFromKnown] = $fetched->getValue();
        }
        $lists = [];
        $planned = [];
        $seriesIds = [];
        if (!array_all($shows, static fn(ServerShow $show): bool => $show->numbersByFile)) {
            $read = $this->held->seriesIds($target->titleId);
            if ($read->isFailure()) {
                return $read;
            }
            $seriesIds = $read->getValue();
        }
        foreach ($shows as $show) {
            $effective = $show->effectiveOrderId($orderId);
            if ($notFetched !== '' && $show->numbersByFile) {
                $lists[$effective] ??= [];
            }
            $read = $this->planShow($server, $target, $show, $effective, $lists);
            if ($read->isFailure()) {
                return $read;
            }
            $planned[$show->remoteId] = $read->getValue();
            // A show the server matched again to another of the same title and year keeps its IDs, so only the list of its order tells it.
            if (!$show->numbersByFile && self::listsAnotherShow($seriesIds, $lists[$effective] ?? [])) {
                return self::refused(self::movedAway($server->name(), $server->connection->type));
            }
        }
        $listedBy = $byFile ? self::listedBy($lists, $target) : '';

        return Result::successWithObject(new EpisodeOrderPlan($target->titleId, $shows, $orderId, $planned, $listedBy, $notFetched, notFetchedFrom: $failedFrom, readsFromKnown: $readsFromKnown), '', LogLevel::Debug);
    }

    /**
     * What the server shows of each file of the series now, beside the episode Tabularr knows the file
     * holds, in no order: each episode the server shows, as a plan that lists no order, so only its
     * `shownNow` says anything. It reads the server's episodes of each library and no listing of an
     * order, so a kept read answers it whatever order the dialog drew the series in. Each file of the
     * series on disk that no episode of the server holds, a special left out, is counted as not held,
     * because the server shows no episode for it.
     *
     * @param non-empty-list<ServerShow> $shows
     * @return Result<EpisodeOrderPlan>
     */
    public function shownNow(OrderServer $server, OrderTarget $target, array $shows): Result
    {
        $mapper = (new PathMapper($server->connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
        $planned = [];
        $onDisk = [];
        $onServer = [];
        foreach ($shows as $show) {
            $episodes = $server->orders->episodes($server->connection, $server->baseUrl, $show);
            if ($episodes->isFailure()) {
                return $episodes;
            }
            $paths = array_merge(...array_map(static fn(ServerEpisode $episode): array => $episode->paths, $episodes->getValue()));
            $local = array_values(array_unique(array_map(PathNormalizer::normalize(...), array_filter(array_map($mapper->toLocal(...), $paths), is_string(...)))));
            $held = $this->held->atPaths($local);
            if ($held->isFailure()) {
                return $held;
            }
            // The held episodes are of every file of the series, so the files on disk are their paths.
            $onDisk += $held->getValue();
            $onServer += array_fill_keys($local, true);
            $planned[$show->remoteId] = self::planned($episodes->getValue(), [], $held->getValue(), $mapper, false, $show->numbersByFile);
        }
        $notHeld = 0;
        foreach ($onDisk as $path => $episodes) {
            $special = $episodes !== [] && array_all($episodes, static fn(HeldEpisode $episode): bool => $episode->season === 0);
            $notHeld += $special || isset($onServer[PathNormalizer::normalize((string) $path)]) ? 0 : 1;
        }

        return Result::successWithObject(new EpisodeOrderPlan($target->titleId, $shows, '', $planned, notHeld: $notHeld), '', LogLevel::Debug);
    }

    /**
     * Fetches every order of the provider the server reads the series from, through the fetch
     * Fetch Other Orders makes for one series, and keeps them, so the provider's order the plan
     * reads next is the one the provider lists now. Where no episode of the server says which
     * provider that is, each provider is asked on its own, so the plan can name the one whose order
     * did not come. Where no provider can be asked, because none is on or none holds an ID of the
     * series, the plan reads what Tabularr stores, which says what is missing.
     *
     * @return Result<array{string, string, bool}> the providers that gave no order, such as TVDB, and
     *         why, '' and '' when each did or could not be asked, and whether Tabularr knows which
     *         provider the server reads the series from
     */
    private function fetchOrders(OrderServer $server, OrderTarget $target): Result
    {
        $from = $this->targets->providerOf($server->connection, $target->titleId);
        if ($from->isFailure()) {
            return $from;
        }
        $known = $from->getValue();
        $failed = [];
        $why = [];
        foreach ($known !== null ? [$known] : [ExternalIdScheme::Tmdb, ExternalIdScheme::Tvdb] as $scheme) {
            $fetched = $this->providerOrders->fetch($target->titleId, only: $scheme);
            if ($fetched->isDatabaseFailure()) {
                return Result::databaseFailure($fetched->getMessage())->withCategory(LogCategory::forClass(self::class))->withCause($fetched);
            }
            $fetched->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
            if ($fetched->isFailure() && !$fetched->isInvalidArgumentFailure()) {
                $failed[] = $scheme->label();
                $why[] = SentenceEnd::of(ReaderMessage::of($fetched));
            }
        }

        return Result::successWithArray([implode(' and ', $failed), implode(' ', $why), $known !== null], '', LogLevel::Debug);
    }

    /**
     * The provider whose order names the episode at each number, by the IDs of the episodes the
     * order lists, or the provider the series is counted from where it lists none.
     *
     * @param array<string, array<string, ServerEpisode>> $lists
     */
    private static function listedBy(array $lists, OrderTarget $target): string
    {
        foreach ($lists as $list) {
            foreach ($list as $episode) {
                foreach ([ExternalIdScheme::Tvdb, ExternalIdScheme::Tmdb] as $scheme) {
                    if (str_starts_with($episode->guid, $scheme->value . '://')) {
                        return $scheme->label();
                    }
                }
            }
        }

        return $target->provider()->label();
    }

    /**
     * Where the server's own listing of the order it shows the series in now has the episode each
     * file holds that the server shows as another episode or as none, by the file's local path, as
     * `[season, number]`. The listing is the server's, not the provider's, so a server that lists two
     * episodes the other way round from TMDB and TheTVDB gets the numbers it reads them at. A file
     * whose episode the listing holds at no number, or at more than one, has none, because a hint
     * could not say which.
     *
     * @param non-empty-list<ServerShow> $shows
     * @return Result<array<string, array{int, int}>>
     */
    public function shownWrongPlaces(OrderServer $server, OrderTarget $target, array $shows): Result
    {
        $mapper = (new PathMapper($server->connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
        $lists = [];
        $places = [];
        foreach ($shows as $show) {
            $effective = $show->effectiveOrderId();
            $read = $this->planShow($server, $target, $show, $effective, $lists);
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $episode) {
                if ($episode->held === null || ($episode->shownNow !== ShownAs::Another && $episode->shownNow !== ShownAs::Unmatched)) {
                    continue;
                }
                $at = array_values(array_unique(array_map(
                    static fn(ServerEpisode $listed): string => $listed->code(),
                    array_filter($lists[$effective], static fn(ServerEpisode $listed): bool => ShownAs::of($episode->held, $listed) === ShownAs::Right),
                )));
                if (count($at) !== 1) {
                    continue;
                }
                $listed = $lists[$effective][$at[0]];
                foreach ($episode->now->paths as $path) {
                    $local = $mapper->toLocal($path);
                    if ($local !== null) {
                        $places[PathNormalizer::normalize($local)] = [$listed->season, $listed->number];
                    }
                }
            }
        }

        return Result::successWithArray($places, '', LogLevel::Debug);
    }

    /**
     * One library's files in an order, with the listing of that order kept in `$lists` by the order,
     * so the libraries that show the series in one order ask for it once.
     *
     * @param array<string, array<string, ServerEpisode>> $lists
     * @return Result<list<PlannedEpisode>>
     */
    private function planShow(OrderServer $server, OrderTarget $target, ServerShow $show, string $effective, array &$lists): Result
    {
        $mapper = (new PathMapper($server->connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
        if (!isset($lists[$effective])) {
            // A server that numbers each episode by its file lists no order, and the provider's
            // order Tabularr stores names the episode at each number.
            $list = $show->numbersByFile
                ? $this->targets->listing($server->connection, $target->titleId, $show, $effective)
                : $server->orders->inOrder($server->connection, $server->baseUrl, $show, $effective);
            if ($list->isFailure()) {
                return $list;
            }
            $lists[$effective] = self::byNumber($list->getValue());
        }
        $episodes = $server->orders->episodes($server->connection, $server->baseUrl, $show);
        if ($episodes->isFailure()) {
            return $episodes;
        }
        $paths = array_merge(...array_map(static fn(ServerEpisode $episode): array => $episode->paths, $episodes->getValue()));
        $held = $this->held->atPaths(array_values(array_unique(array_map(PathNormalizer::normalize(...), array_filter(array_map($mapper->toLocal(...), $paths), is_string(...))))));
        if ($held->isFailure()) {
            return $held;
        }

        return Result::successWithArray(self::planned($episodes->getValue(), $lists[$effective], $held->getValue(), $mapper, $show->marksFollowEpisode, $show->numbersByFile), '', LogLevel::Debug);
    }

    /**
     * The server's id of the order that fits a series best, of the provider the server reads the
     * series from, '' where none is counted or the server has no id for it: the id of the order the
     * show lists as that order, or else the id Plex gives it.
     */
    public function bestOf(OrderTarget $target, ?ServerShow $show = null): string
    {
        return self::bestId($target, $show) ?? '';
    }

    /**
     * {@see bestOf()}, null where none is counted or the server has no id for the order. Jellyfin
     * and Emby list each order by what it names of TMDB's and of TVDB's orders, and Plex names
     * TMDB's by `tmdbAiring` and its groups' ids, and TVDB's aired, DVD, and absolute orders by ids
     * of its own, and none of TVDB's alternates.
     */
    private static function bestId(OrderTarget $target, ?ServerShow $show): ?string
    {
        if ($target->bestOrder === '') {
            return null;
        }
        $tvdb = $target->provider() === ExternalIdScheme::Tvdb;
        $listed = $show === null ? null : array_find($show->orders, static fn(ShowOrder $order): bool => ($tvdb ? $order->tvdb : $order->tmdb) === $target->bestOrder);
        if ($listed !== null) {
            return $listed->id;
        }
        $id = match (true) {
            $tvdb                                              => ServerShow::orderIdOf(ExternalIdScheme::Tvdb, EpisodeOrder::tryFrom($target->bestOrder) ?? EpisodeOrder::Alternate),
            $target->bestOrder === EpisodeOrder::Aired->value  => ServerShow::orderIdOf(ExternalIdScheme::Tmdb, EpisodeOrder::Aired),
            default                                            => ServerShow::orderIdOf(ExternalIdScheme::Tmdb, EpisodeOrder::Alternate, $target->bestOrder),
        };

        return $id !== '' ? $id : null;
    }

    /** Why a series has no best fit yet, which names the provider whose orders are counted for it and the server. */
    private static function noneCounted(OrderTarget $target, string $serverLabel): string
    {
        $provider = $target->provider()->label();

        return $target->readsFrom === null
            ? 'No ' . $provider . ' order is counted yet, and no episode ' . $serverLabel . " shows of this series holds a provider's ID."
            : 'No ' . $provider . ' order is counted yet, and ' . $serverLabel . ' reads this series from ' . $provider . '.';
    }

    /** @param non-empty-list<ServerShow> $shows */
    private static function whyNotPinned(array $shows): string
    {
        $tvdb = array_filter($shows, static fn(ServerShow $show): bool => ServerShow::isTvdb($show->libraryOrderId));

        return match (true) {
            $shows[0]->orderId !== ''     => 'Has its own order.',
            $tvdb === []                  => 'Follows TMDB today.',
            count($tvdb) < count($shows)  => 'Its libraries follow different orders.',
            default                       => '',
        };
    }

    /**
     * @param list<ServerEpisode> $list
     * @return array<string, ServerEpisode> the first of each number
     */
    private static function byNumber(array $list): array
    {
        $byNumber = [];
        foreach ($list as $episode) {
            $byNumber[$episode->code()] ??= $episode;
        }

        return $byNumber;
    }

    /**
     * @param list<ServerEpisode> $episodes
     * @param array<string, ServerEpisode> $list by number
     * @param array<string, list<HeldEpisode>> $held by path
     * @param bool $marksMove Whether the server keeps a watch mark by the episode rather than by the
     *                        item, as Plex and Emby do, so a change can move it to another file.
     * @param bool $byFile Whether the server numbers each episode by its file, so the list is the provider's order.
     * @return list<PlannedEpisode>
     */
    private static function planned(array $episodes, array $list, array $held, PathMapper $mapper, bool $marksMove = true, bool $byFile = false): array
    {
        usort($episodes, static fn(ServerEpisode $a, ServerEpisode $b): int => [$a->season, $a->number, $a->remoteId] <=> [$b->season, $b->number, $b->remoteId]);
        $then = [];
        $atPath = [];
        foreach ($episodes as $episode) {
            $then[$episode->remoteId] = isset($list[$episode->code()]) ? $list[$episode->code()]->guid : 'local://' . $episode->remoteId;
            foreach ($episode->paths as $path) {
                $local = $mapper->toLocal($path);
                if ($local !== null) {
                    $atPath[PathNormalizer::normalize($local)][] = $episode->remoteId;
                }
            }
        }
        $origins = $marksMove ? WatchMarkMoves::origins($episodes, $then) : [];

        return array_map(static function (ServerEpisode $episode) use ($list, $held, $mapper, $atPath, $origins, $byFile): PlannedEpisode {
            $holds = null;
            foreach ($episode->paths as $path) {
                $local = $mapper->toLocal($path);
                if ($local === null) {
                    continue;
                }
                $path = PathNormalizer::normalize($local);
                $known = $held[$path] ?? [];
                $there = $atPath[$path] ?? [];
                $part = array_search($episode->remoteId, $there, true);
                $holds ??= $part !== false && count($known) === count($there) ? $known[$part] : null;
            }

            return new PlannedEpisode($episode, $holds, $list[$episode->code()] ?? null, $origins[$episode->remoteId] ?? [$episode->remoteId], $byFile);
        }, $episodes);
    }

    /**
     * Whether an order's list, which a server that lists its own orders reads for the show it holds
     * now, is the list of another show than the series': of a provider of which Tabularr keeps at
     * least three episode IDs of the series, `$seriesIds`, it lists episodes, and not one of them is
     * an episode of the series. The series' own show lists some of its episodes in every order, even
     * an order that lists only a few seasons, such as a DVD order of the seasons that came out on DVD,
     * so only another show lists none of them, and it does whatever files the person holds. Plex keeps
     * the IDs of the show before when a person matches the item to another show of the same title and
     * year, so a sync cannot tell the two apart, but the list of an order is the new show's. Of fewer
     * than three episodes a list of the series' own show may hold none, so such a provider tells
     * nothing, and the check of the item's GUID in {@see shows()} is the only guard of such a series.
     *
     * @param array<string, list<string>> $seriesIds The IDs of every episode of the series the providers list, by scheme.
     * @param array<array-key, ServerEpisode> $list The episodes the order lists.
     */
    public static function listsAnotherShow(array $seriesIds, array $list): bool
    {
        $compared = false;
        foreach ($seriesIds as $scheme => $ids) {
            $listed = array_merge(...array_values(array_map(static fn(ServerEpisode $episode): array => $episode->ids[$scheme] ?? [], $list)));
            if (count(array_unique($ids)) < 3 || $listed === []) {
                continue;
            }
            if (array_intersect($listed, $ids) !== []) {
                return false;
            }
            $compared = true;
        }

        return $compared;
    }

    /**
     * Whether an order's list holds the episodes of the files Tabularr knows, which tells the show
     * the list is of. Of a provider whose episode IDs Tabularr knows for at least three files, a list
     * that holds one of them is the same show's, because the same show lists the files' episodes in
     * every order of that provider, at other numbers where the orders differ, and a list that holds
     * none of them is another show's. It is null where no provider can tell, because fewer than three
     * files have its IDs or the list holds none of its IDs, so a list of one or two odd files decides
     * nothing.
     *
     * @param array<array-key, list<HeldEpisode>> $held The episodes each file holds, by the file.
     * @param array<array-key, ServerEpisode> $list The episodes the order lists.
     * @return bool|null true for the same show, false for another, null where it cannot tell
     */
    public static function listsKnownEpisodes(array $held, array $list): ?bool
    {
        $known = [];
        foreach ($held as $file => $episodes) {
            foreach ($episodes as $episode) {
                foreach ($episode->ids as $scheme => $ids) {
                    if ($ids !== []) {
                        $known[$scheme] ??= ['files' => [], 'ids' => []];
                        $known[$scheme]['files'][$file] = true;
                        array_push($known[$scheme]['ids'], ...$ids);
                    }
                }
            }
        }
        $compared = false;
        foreach ($known as $scheme => $of) {
            $listed = array_merge(...array_values(array_map(static fn(ServerEpisode $episode): array => $episode->ids[$scheme] ?? [], $list)));
            if (count($of['files']) < 3 || $listed === []) {
                continue;
            }
            if (array_intersect($listed, $of['ids']) !== []) {
                return true;
            }
            $compared = true;
        }

        return $compared ? false : null;
    }

    /**
     * Why an order is not set on a series the server named `$server`, of the type `$type`, such as
     * plex, now matches to another show, and what a person does where that show is wrong: the
     * server's own control that matches the series again, such as Fix Match in Plex and Identify
     * in Jellyfin and Emby.
     */
    public static function movedAway(string $server, string $type): string
    {
        $control = ConnectionTypes::find($type)->rematchControl ?? 'Identify';

        return $server . ' now matches this series to another show. If that show is wrong, choose ' . $control . ' on the series in ' . $server . '.';
    }

    /** @return Result<never> */
    private static function refused(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
