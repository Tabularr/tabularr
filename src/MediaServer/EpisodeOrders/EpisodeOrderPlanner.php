<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Config\Model\PathMapper;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SentenceEnd;
use App\Core\Utils\SettingsPath;
use App\Library\EpisodeGuard\HeldEpisode;
use App\Library\EpisodeGuard\HeldEpisodeRepository;
use App\Library\EpisodeGuard\HeldEpisodesRead;
use App\Library\Scanner\FilesGoneFromDisk;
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
    public const string ELSEWHERE = 'Tabularr set its order on another media server than the one at this address now, as the server\'s own ID says. Undo works once that server answers here again. When it will not come back, ' . NameMark::OPEN . 'Forget Earlier Server' . NameMark::CLOSE . ' in ' . NameMark::OPEN . SettingsPath::Connections->value . NameMark::CLOSE . ' forgets the change.';

    public function __construct(
        private readonly HeldEpisodeRepository $held,
        private readonly OrderTargetRepository $targets,
        private readonly ResultHandler $resultHandler,
        private readonly EpisodeOrderFetch $providerOrders,
        private readonly SameShowAnswerRepository $answers,
        private readonly FilesGoneFromDisk $filesGone,
    ) {}

    /**
     * The series in every library of the server, its items in the app's libraries first. A series
     * the server no longer holds, matched to nothing, holds as two shows, or now matches to another
     * show than the one its last read stored is refused, so no order is set on another show. Plex gives
     * the same show a new GUID too, so a series whose item has one is said to match another show only
     * where a sync checked that GUID and found so, see {@see SameShowCheck}, and else only to have a
     * new ID, which the next sync checks, or which no sync can check where Tabularr knows too few
     * episodes of the series.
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
        $moved = array_find($shows, static fn(ServerShow $show): bool => !$target->stillHolds($show));
        if ($moved !== null) {
            return self::refused(match (true) {
                !$target->heldBack($moved) || $this->foundAnother($server, $moved) => self::movedAway($label, $server->connection->type),
                $this->knowsTooFewEpisodes($target)                                => self::tooFewToCheck($label),
                default                                                            => $label . ' shows this series under a new ID. The next sync of ' . $label . ' checks whether it is still the same show.',
            });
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
            $wish->kind === OrderWishKind::Best && ($best === null || ($show->numbersByFile && !$show->offers($best))) => $serverLabel . ' does not offer the ' . $target->provider()->label() . ' order with the most files of this series at their own episode numbers.',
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
     * order the provider did not give again tells no file's place, which the plan says. The plan
     * keeps the files of the series on disk that the server holds no episode of, as
     * {@see shownNow()} does, so the dialog of the files a media server shows wrong lists them.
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
        $onDisk = [];
        $heldRead = new HeldEpisodesRead();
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
            $read = $this->planShow($server, $target, $show, $effective, $lists, $heldRead, $onDisk);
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
        $mapper = (new PathMapper($server->connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
        $notHeld = $this->filesNotHeld($target, $planned, $onDisk, $mapper, $heldRead);
        if ($notHeld->isFailure()) {
            return $notHeld;
        }

        return Result::successWithObject(new EpisodeOrderPlan($target->titleId, $shows, $orderId, $planned, $listedBy, $notFetched, $notHeld->getValue(), $failedFrom, $readsFromKnown), '', LogLevel::Debug);
    }

    /**
     * What the server shows of each file of the series now, beside the episode Tabularr knows the file
     * holds, in no order: each episode the server shows, as a plan that lists no order, so only its
     * `shownNow` says anything. It reads the server's episodes of each library and no listing of an
     * order, so a kept read answers it whatever order the dialog drew the series in. Each file of the
     * series on disk that no episode of the server holds, a special left out, is kept as not held,
     * because the server shows no episode for it, and an episode the server lists at a path that is
     * no longer on disk is marked so, {@see PlannedEpisode::$onDisk}. The episodes the files hold are
     * read once for all the libraries, and once for the request where `$read` is the request's.
     *
     * @param non-empty-list<ServerShow> $shows
     * @return Result<EpisodeOrderPlan>
     */
    public function shownNow(OrderServer $server, OrderTarget $target, array $shows, ?HeldEpisodesRead $read = null): Result
    {
        $mapper = (new PathMapper($server->connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
        $read ??= new HeldEpisodesRead();
        $planned = [];
        $onDisk = [];
        foreach ($shows as $show) {
            $episodes = $server->orders->episodes($server->connection, $server->baseUrl, $show);
            if ($episodes->isFailure()) {
                return $episodes;
            }
            $paths = self::localPaths($episodes->getValue(), $mapper);
            $held = $this->held->atPaths($paths, $read);
            if ($held->isFailure()) {
                return $held;
            }
            $onDisk += $held->getValue();
            $planned[$show->remoteId] = self::planned($episodes->getValue(), [], $held->getValue(), $this->gone($target, $episodes->getValue(), $held->getValue(), $mapper, $read), $mapper, false, $show->numbersByFile);
        }
        $notHeld = $this->filesNotHeld($target, $planned, $onDisk, $mapper, $read);
        if ($notHeld->isFailure()) {
            return $notHeld;
        }

        return Result::successWithObject(new EpisodeOrderPlan($target->titleId, $shows, '', $planned, notHeldFiles: $notHeld->getValue()), '', LogLevel::Debug);
    }

    /**
     * The files of the series on disk that no episode of the server holds, a special left out, with
     * the episodes each holds, by local path. The files on disk are those of every series Tabularr
     * found at the server's paths, `$onDisk`, and the series' own, which are read too, because a
     * server that lists every file of the series at a path where it no longer is, such as its old file
     * name after Rename in Sonarr, names no path Tabularr finds the series at. The series' own files
     * count only where the server's paths reach this disk, because a server whose paths name no file
     * and no folder here, such as one whose connection lacks a path mapping, says nothing of which
     * files it holds, and every file of the series would be missing on it. A server that lists no
     * episode at all names no path to doubt, and every file is missing on it, as in Jellyfin for a
     * series that is new to it until its next library scan, so an empty answer never reads as a series
     * the server shows right.
     *
     * @param array<array-key, list<PlannedEpisode>> $planned The server's episodes, by the server's id of the show.
     * @param array<string, list<HeldEpisode>> $onDisk The episodes of the files Tabularr found at the server's paths, by path.
     * @return Result<array<string, list<HeldEpisode>>>
     */
    private function filesNotHeld(OrderTarget $target, array $planned, array $onDisk, PathMapper $mapper, HeldEpisodesRead $read): Result
    {
        $episodes = array_merge(...array_values($planned));
        if ($onDisk !== [] || $episodes === [] || array_any($episodes, static fn(PlannedEpisode $episode): bool => !$episode->onDisk)) {
            $own = $read->ofTitle($target->titleId, $this->held->ofTitle(...));
            if ($own->isFailure()) {
                return $own;
            }
            $onDisk += $own->getValue();
        }
        $onServer = array_fill_keys(self::localPaths(array_map(static fn(PlannedEpisode $episode): ServerEpisode => $episode->now, $episodes), $mapper), true);
        $notHeld = [];
        foreach ($onDisk as $path => $held) {
            $special = $held !== [] && array_all($held, static fn(HeldEpisode $episode): bool => $episode->season === 0);
            if (!$special && !isset($onServer[PathNormalizer::normalize((string) $path)])) {
                $notHeld[(string) $path] = $held;
            }
        }

        return Result::successWithArray($notHeld, '', LogLevel::Debug);
    }

    /**
     * The local paths of the files of these episodes, each once, a path the server's path mappings
     * map to none left out.
     *
     * @param list<ServerEpisode> $episodes
     * @return list<string>
     */
    private static function localPaths(array $episodes, PathMapper $mapper): array
    {
        $paths = array_merge(...array_map(static fn(ServerEpisode $episode): array => $episode->paths, $episodes));

        return array_values(array_unique(array_map(PathNormalizer::normalize(...), array_filter(array_map($mapper->toLocal(...), $paths), is_string(...)))));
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
     * whose episode the listing holds at no number, or at more than one, has null, because a hint
     * could not say which.
     *
     * @param non-empty-list<ServerShow> $shows
     * @return Result<array<string, array{int, int}|null>>
     */
    public function shownWrongPlaces(OrderServer $server, OrderTarget $target, array $shows): Result
    {
        $mapper = (new PathMapper($server->connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
        $lists = [];
        $places = [];
        $heldRead = new HeldEpisodesRead();
        $onDisk = [];
        foreach ($shows as $show) {
            $effective = $show->effectiveOrderId();
            $read = $this->planShow($server, $target, $show, $effective, $lists, $heldRead, $onDisk);
            if ($read->isFailure()) {
                return $read;
            }
            // Each file of an item by itself, because Plex may show one of two files it plays as one episode right.
            foreach (array_merge(...array_map(static fn(PlannedEpisode $item): array => $item->asFiles(), $read->getValue())) as $episode) {
                if ($episode->held === null || ($episode->shownNow !== ShownAs::Another && $episode->shownNow !== ShownAs::Unmatched)) {
                    continue;
                }
                $at = array_values(array_unique(array_map(
                    static fn(ServerEpisode $listed): string => $listed->code(),
                    array_filter($lists[$effective], static fn(ServerEpisode $listed): bool => ShownAs::of($episode->held, $listed) === ShownAs::Right),
                )));
                $listed = count($at) === 1 ? $lists[$effective][$at[0]] : null;
                foreach ($episode->now->paths as $path) {
                    $local = $mapper->toLocal($path);
                    if ($local !== null) {
                        $places[PathNormalizer::normalize($local)] = $listed === null ? null : [$listed->season, $listed->number];
                    }
                }
            }
        }

        return Result::successWithArray($places, '', LogLevel::Debug);
    }

    /**
     * One library's files in an order, with the listing of that order kept in `$lists` by the order,
     * so the libraries that show the series in one order ask for it once. The episodes of the files
     * Tabularr finds at the library's paths are added to `$onDisk`, and each series is read once
     * for every library through `$read`.
     *
     * @param array<string, array<string, ServerEpisode>> $lists
     * @param array<string, list<HeldEpisode>> $onDisk by path
     * @return Result<list<PlannedEpisode>>
     */
    private function planShow(OrderServer $server, OrderTarget $target, ServerShow $show, string $effective, array &$lists, HeldEpisodesRead $read, array &$onDisk): Result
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
        $paths = self::localPaths($episodes->getValue(), $mapper);
        $held = $this->held->atPaths($paths, $read);
        if ($held->isFailure()) {
            return $held;
        }
        $onDisk += $held->getValue();

        return Result::successWithArray(self::planned($episodes->getValue(), $lists[$effective], $held->getValue(), $this->gone($target, $episodes->getValue(), $held->getValue(), $mapper, $read), $mapper, $show->marksFollowEpisode, $show->numbersByFile), '', LogLevel::Debug);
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
        $listed = $show === null ? null : array_find($show->orders, static fn(ShowOrder $order): bool => ($tvdb ? $order->tvdb : $order->tmdb) === $target->bestOrder)
            ?? array_find($show->orders, static fn(ShowOrder $order): bool => !$tvdb && $target->bestGroup !== '' && $order->tmdb === '' && $order->tmdbGroup === $target->bestGroup);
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
     * @param array<string, true> $gone the paths whose file is gone, {@see gone()}
     * @param bool $marksMove Whether the server keeps a watch mark by the episode rather than by the
     *                        item, as Plex and Emby do, so a change can move it to another file.
     * @param bool $byFile Whether the server numbers each episode by its file, so the list is the provider's order.
     * @return list<PlannedEpisode>
     */
    private static function planned(array $episodes, array $list, array $held, array $gone, PathMapper $mapper, bool $marksMove = true, bool $byFile = false): array
    {
        $episodes = ServerEpisode::ofOneLibrary($episodes);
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

        return array_map(static function (ServerEpisode $episode) use ($list, $held, $gone, $mapper, $atPath, $origins, $byFile): PlannedEpisode {
            $holds = null;
            $fileHolds = [];
            $locals = [];
            $files = [];
            foreach ($episode->paths as $path) {
                $local = $mapper->toLocal($path);
                if ($local === null) {
                    $files[] = ['path' => $path, 'held' => null, 'onDisk' => true, 'fileHolds' => []];
                    continue;
                }
                $local = PathNormalizer::normalize($local);
                $locals[] = $local;
                $known = $held[$local] ?? [];
                $there = $atPath[$local] ?? [];
                $part = array_search($episode->remoteId, $there, true);
                $fileIs = $part !== false && count($known) === count($there) ? $known[$part] : null;
                $holdsMore = count($known) > count($there) ? $known : [];
                $files[] = ['path' => $path, 'held' => $fileIs, 'onDisk' => !isset($gone[$local]), 'fileHolds' => $fileIs === null ? $holdsMore : []];
                $holds ??= $fileIs;
                $fileHolds = $fileHolds === [] ? $holdsMore : $fileHolds;
            }

            return new PlannedEpisode($episode, $holds, $list[$episode->code()] ?? null, $origins[$episode->remoteId] ?? [$episode->remoteId], $byFile, $locals === [] || !array_all($locals, static fn(string $local): bool => isset($gone[$local])), $holds === null ? $fileHolds : [], count($files) > 1 ? $files : []);
        }, $episodes);
    }

    /**
     * The local paths of these episodes the server lists a file at that is gone from disk, such as
     * its old file name after Rename in Sonarr or its old folder after Sonarr moved the series to
     * another library folder, {@see FilesGoneFromDisk}. An episode all of whose files are gone is not
     * on disk. Every other path may hold its file, because a drive or share that is not mounted, a
     * connection that lacks a path mapping, and a file the folder watcher has not added yet say
     * nothing of one that is gone. A path that names a file of the series in another spelling names a
     * file that is there: a server on a Mac may write an accent in another Unicode form than the
     * disk, and one on Windows may list any letter case. Only a path Tabularr's index holds no live
     * file at is looked at, so a series whose files the index knows costs no look at the disk.
     *
     * @param list<ServerEpisode> $episodes
     * @param array<string, list<HeldEpisode>> $held The episodes of the files the index holds, by path.
     * @return array<string, true>
     */
    private function gone(OrderTarget $target, array $episodes, array $held, PathMapper $mapper, HeldEpisodesRead $read): array
    {
        $gone = $this->filesGone->among(array_values(array_filter(self::localPaths($episodes, $mapper), static fn(string $path): bool => !isset($held[$path]))));
        if ($gone === []) {
            return [];
        }
        $own = $read->ofTitle($target->titleId, $this->held->ofTitle(...))->log($this->resultHandler, __METHOD__);
        if ($own->isFailure()) {
            return [];
        }
        $composed = [];
        $folded = [];
        foreach (array_keys($own->getValue()) as $path) {
            $composed[PathNormalizer::composed((string) $path)] = true;
            $folded[PathNormalizer::remoteMatchKey((string) $path)] = true;
        }
        foreach ($episodes as $episode) {
            foreach ($episode->paths as $remote) {
                $local = PathNormalizer::normalize($mapper->toLocal($remote) ?? '');
                if (isset($composed[PathNormalizer::composed($local)]) || (PathNormalizer::isWindowsPath(PathNormalizer::normalize($remote)) && isset($folded[PathNormalizer::remoteMatchKey($local)]))) {
                    unset($gone[$local]);
                }
            }
        }

        return $gone;
    }

    /**
     * Whether an order's list, which a server that lists its own orders reads for the show it holds
     * now, is the list of another show than the series', as {@see listsSeriesEpisodes()} tells it.
     * Plex keeps the IDs of the show before when a person matches the item to another show of the same
     * title and year, so a sync cannot tell the two apart, but the list of an order is the new show's.
     * Where the series' IDs cannot tell, the check of the item's GUID in {@see shows()} is the only
     * guard of the series.
     *
     * @param array<string, list<string>> $seriesIds The IDs of every episode of the series the providers list, by scheme.
     * @param array<array-key, ServerEpisode> $list The episodes the order lists.
     */
    public static function listsAnotherShow(array $seriesIds, array $list): bool
    {
        return self::listsSeriesEpisodes($seriesIds, $list) === false;
    }

    /**
     * Whether an order's list holds episodes of the series, which tells the show the list is of. Of a
     * provider of which Tabularr keeps at least three episode IDs of the series, `$seriesIds`, a list
     * that holds one of them is the same show's, because the same show lists some of its episodes in
     * every order, even an order that lists only a few seasons, such as a DVD order of the seasons that
     * came out on DVD, whatever files the person holds. A list that holds none of them is another
     * show's. It is null where no provider can tell, because Tabularr keeps fewer than three episodes
     * of the series of it, of which a list of the series' own show may hold none, or the list holds
     * none of its IDs. Set Episode Order refuses a list of another show by this test, and a sync takes
     * a new GUID Plex gives the same show by it, so the two never disagree.
     *
     * @param array<string, list<string>> $seriesIds The IDs of every episode of the series the providers list, by scheme.
     * @param array<array-key, ServerEpisode> $list The episodes the order lists.
     * @return bool|null true for the same show, false for another, null where it cannot tell
     */
    public static function listsSeriesEpisodes(array $seriesIds, array $list): ?bool
    {
        $compared = false;
        foreach ($seriesIds as $scheme => $ids) {
            $listed = array_merge(...array_values(array_map(static fn(ServerEpisode $episode): array => $episode->ids[$scheme] ?? [], $list)));
            if (!self::tellsAShow([$scheme => $ids]) || $listed === []) {
                continue;
            }
            if (array_intersect($listed, $ids) !== []) {
                return true;
            }
            $compared = true;
        }

        return $compared ? false : null;
    }

    /** Whether no sync can check a new GUID of the series, because Tabularr knows too few of its episodes, {@see tellsAShow()}. */
    private function knowsTooFewEpisodes(OrderTarget $target): bool
    {
        $ids = $this->held->seriesIds($target->titleId)->log($this->resultHandler, __METHOD__);

        return $ids->isSuccess() && !self::tellsAShow($ids->getValue());
    }

    /** What the card, the dialog, and a run say of a series under a new GUID that no sync can check. */
    public static function tooFewToCheck(string $label): string
    {
        return $label . ' shows this series under a new ID, and Tabularr could not check whether it is still the same show, because it knows the episode IDs of too few episodes of the series. Look at the series in ' . $label . ' to see which show it is.';
    }

    /** Whether a sync checked the GUID the server gives this item now and found that it names another show. */
    private function foundAnother(OrderServer $server, ServerShow $show): bool
    {
        $found = $this->answers->namesAnother($server->connection->id, $show->remoteId, $show->guid)->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() && $found->getValue();
    }

    /**
     * Whether the episode IDs Tabularr keeps of a series can tell the show of a list, because of one
     * provider they are at least three, so a caller reads no list where they cannot.
     *
     * @param array<string, list<string>> $seriesIds The IDs of every episode of the series the providers list, by scheme.
     */
    public static function tellsAShow(array $seriesIds): bool
    {
        return array_any($seriesIds, static fn(array $ids): bool => count(array_unique($ids)) >= 3);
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
