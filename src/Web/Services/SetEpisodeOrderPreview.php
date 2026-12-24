<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\HeldEpisodesRead;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlanner;
use App\MediaServer\EpisodeOrders\KeptOrderRead;
use App\MediaServer\EpisodeOrders\KeptOrderRepository;
use App\MediaServer\EpisodeOrders\KeptOrderState;
use App\MediaServer\EpisodeOrders\KeptOrderSummary;
use App\MediaServer\EpisodeOrders\OrderChange;
use App\MediaServer\EpisodeOrders\OrderChangeRepository;
use App\MediaServer\EpisodeOrders\OrderServer;
use App\MediaServer\EpisodeOrders\OrderServerFactory;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\MediaServer\EpisodeOrders\OrderTargetRepository;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\MediaServer\EpisodeOrders\OrderWishKind;
use App\MediaServer\EpisodeOrders\SameShowCheck;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowRefresh;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeServerShows;
use App\Web\Presenters\OrderPreview;

/**
 * What the Set Episode Order in Media Servers dialog shows of each series. It asks Plex and changes nothing
 * on it.
 *
 * What Plex answered about a series is kept in runtime.db (see {@see KeptOrderRepository}), so a
 * later open draws the series from the kept read and asks Plex and its metadata service nothing.
 * {@see check()} compares the fingerprints of a page of series with what Plex answers now, in a few
 * requests, and forgets each read that no longer holds, so the next read of that series asks Plex
 * again. The run that sets an order never uses a kept read.
 */
// Not final: the detail panel's tests double it.
class SetEpisodeOrderPreview
{
    public function __construct(
        private readonly OrderServerFactory $servers,
        private readonly OrderTargetRepository $targets,
        private readonly OrderChangeRepository $changes,
        private readonly EpisodeOrderPlanner $planner,
        private readonly ConnectionRepository $connections,
        private readonly EpisodeOrderReview $review,
        private readonly KeptOrderRepository $kept,
        private readonly ResultHandler $resultHandler,
        private readonly MonotonicClock $clock,
        private readonly LoggerInterface $logger,
        private readonly ShowRefresh $refresher,
        private readonly SameShowCheck $sameShow,
        private readonly MediaServerOwedReadRepository $owedReads,
        private readonly ?ConnectionReach $reach = null,
    ) {}

    /** What the dialog's read did about a server it could not read. */
    private const string NOT_READ = 'Tabularr could not read the series there';

    /**
     * The connections whose servers hold one of these series.
     *
     * @param list<int> $titleIds
     * @return list<Connection>
     */
    public function connections(array $titleIds): array
    {
        $types = $this->servers->types();
        $keys = $types === [] || $titleIds === [] ? null : $this->targets->connectionKeys($titleIds, $types)->log($this->resultHandler, __METHOD__);
        $held = $keys !== null && $keys->isSuccess() ? $keys->getValue() : [];

        return array_values(array_filter($this->servers->connections(), static fn(Connection $connection): bool => in_array($connection->id, $held, true)));
    }

    /**
     * The titles among these that a server with orders holds as series.
     *
     * @param list<int> $titleIds
     * @return list<int>
     */
    public function titlesWithOrders(array $titleIds): array
    {
        $held = [];
        foreach ($titleIds === [] ? [] : $this->servers->connections() as $connection) {
            $targets = $this->targets->targets($connection, $titleIds)->log($this->resultHandler, __METHOD__);
            foreach ($targets->isSuccess() ? $targets->getValue() : [] as $target) {
                $held[$target->titleId] = true;
            }
        }

        return array_keys($held);
    }

    /** The connection with this key, when its server has orders. */
    public function connection(string $key): ?Connection
    {
        return array_find($this->servers->connections(), static fn(Connection $connection): bool => $connection->id === $key);
    }

    /** The connection with this key that is turned on and whose server has orders, for {@see keptShownNow()}, which needs no address or key. */
    public function keptConnection(string $key): ?Connection
    {
        return $this->servers->keptReadConnection($key);
    }

    /**
     * @param list<int> $titleIds
     * @return Result<list<OrderTarget>>
     */
    public function targets(Connection $connection, array $titleIds): Result
    {
        return $this->targets->targets($connection, $titleIds);
    }

    /** @return Result<int> */
    public function rowId(Connection $connection): Result
    {
        return $this->connections->getIdByConfigKey($connection->id);
    }

    /**
     * One series in the order asked for, or with no order chosen, from its kept read where one
     * holds and from Plex otherwise. With `$fresh` the server is always asked, whatever read is kept.
     *
     * @return Result<OrderPreview>
     */
    public function read(Connection $connection, int $titleId, ?OrderWish $wish, bool $fresh = false): Result
    {
        $read = $this->readMany($connection, [$titleId => $wish], fresh: $fresh);

        return $read->isFailure() ? $read : $read->getValue()[$titleId];
    }

    /**
     * Several series, each in the order asked for it, by title id. No account's watch history is
     * read, because a server with dozens of accounts takes a request for each, and Set Order reads
     * it for the series it saves. With `$keptOnly` a series is drawn from its kept read alone, and
     * one whose kept read lacks something the order asked for needs, such as the listing of that
     * order, is left out, so Plex and its metadata service are asked nothing.
     *
     * @param array<int, OrderWish|null> $wishes by title id
     * @return Result<array<int, Result<OrderPreview>>>
     */
    public function readMany(Connection $connection, array $wishes, bool $keptOnly = false, bool $fresh = false): Result
    {
        $server = $this->servers->create($connection);
        $targets = $this->targets->targets($connection, array_keys($wishes));
        $rowId = $this->connections->getIdByConfigKey($connection->id);
        if ($targets->isFailure()) {
            return $targets;
        }
        if ($rowId->isFailure()) {
            return $rowId;
        }
        $byTitle = [];
        foreach ($targets->getValue() as $target) {
            $byTitle[$target->titleId] = $target;
        }
        $moved = $this->targets->movedAway($connection, array_values(array_diff(array_keys($wishes), array_keys($byTitle))))->log($this->resultHandler, __METHOD__);
        $movedAway = $moved->isSuccess() ? $moved->getValue() : [];
        $round = new SetEpisodeOrderRound($rowId->getValue(), time());
        // A server the connection monitor holds unavailable is asked nothing, and each series says
        // so, since when, and why.
        $notRead = $this->reach?->notRead();
        if ($notRead !== null && $this->reach?->heldUnavailable($connection, $notRead) === true) {
            $round->notRead = $notRead->sentences(self::NOT_READ, self::NOT_READ);
        }
        $previews = [];
        foreach ($wishes as $titleId => $wish) {
            $target = $byTitle[$titleId] ?? null;
            if ($server === null || $target === null) {
                $why = isset($movedAway[$titleId]) ? EpisodeOrderPlanner::movedAway(LogText::name($connection->name), $connection->type) : LogText::name($connection->name) . ' does not hold this series.';
                $previews[$titleId] = Result::invalidArgumentFailure($why, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
                continue;
            }
            $kept = $fresh ? null : $this->kept->find($round->rowId, $titleId)->log($this->resultHandler, __METHOD__);
            $keptRead = $kept !== null && $kept->isSuccess() ? $kept->getValue() : null;
            if ($keptOnly && $keptRead === null) {
                continue;
            }
            if ($round->notRead !== '' && $keptRead === null) {
                $previews[$titleId] = Result::successWithObject(new OrderPreview($target->titleId, $target->name, [], null, $round->notRead, null, server: $server->typeLabel()), '', LogLevel::Debug);
                continue;
            }
            $one = $this->readOne($round, $server, $target, $wish, $keptRead, $keptOnly);
            if ($one !== null) {
                $previews[$titleId] = $one;
            }
        }

        return Result::successWithArray($previews, '', LogLevel::Debug);
    }

    /**
     * What the server shows of the series by the read the dialog kept, as a card's cell and panel
     * count it, or null where no read is kept, it holds no episode of the series, or a sync stored a
     * change to one of the series' episodes there after it, because the newer read is the count.
     * With `$read` the episodes the series' files hold are read once for the request that made it.
     */
    public function keptShows(Connection $connection, int $titleId, ?HeldEpisodesRead $read = null): ?EpisodeServerShows
    {
        $rowId = $this->connections->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
        if ($rowId->isFailure()) {
            return null;
        }
        $states = $this->kept->states($rowId->getValue(), [$titleId])->log($this->resultHandler, __METHOD__);
        $state = $states->isSuccess() ? $states->getValue()[$titleId] ?? null : null;
        $synced = $state === null ? null : $this->kept->syncedAt($rowId->getValue(), $titleId)->log($this->resultHandler, __METHOD__);
        if ($state === null || $synced === null || $synced->isFailure() || $synced->getValue() > $state->readAt) {
            return null;
        }
        $plan = $this->keptShownNow($connection, $titleId, $read);
        $shows = $plan === null ? null : EpisodeServerShows::ofKeptRead($plan, $connection->name, OrderServer::labelOf($connection), $rowId->getValue(), $connection->type, $this->review->readsHints($connection->type));
        if ($shows === null) {
            return null;
        }
        $at = $this->applyingAt($connection, $titleId);
        // The dialog's own read of the server counts, unless it found renamed files missing there still.
        $renamedAt = $shows->notHeld > 0 ? $this->review->renamedReadAt($titleId, $rowId->getValue()) : '';
        $shows = $at === '' ? $shows : $shows->withApplying($at);
        // A read from before the rename knew the old file names, and the server has not answered since.
        $unreadAt = $this->review->unansweredReadAt($titleId, $rowId->getValue(), $state->readAt);
        $shows = $unreadAt === null ? $shows : $shows->withUnread($unreadAt);

        return $renamedAt === '' ? $shows : $shows->withRenamed($renamedAt);
    }

    /**
     * When Tabularr reads the series again on the server while the server does not show the order
     * Set Episode Order set yet, as a time of day, '' when it does, so the cell and the dialog of the
     * files the server shows wrong say that the server is still applying the order and count nothing.
     */
    public function applyingAt(Connection $connection, int $titleId): string
    {
        $rowId = $this->connections->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);

        return $rowId->isFailure() ? '' : $this->review->applyingOrders([$titleId])[$titleId][$rowId->getValue()] ?? '';
    }

    /**
     * The row of a card drawn on its own, with each media server whose newest read of the series is
     * the one the dialog kept counted from that read, so the season table's cell and the server's
     * panel under it read one count. A server whose kept read is older than a sync's change, or gives
     * no count, keeps what the sync stored. The episodes the series' files hold are read once for
     * the card, however many servers and libraries count them.
     */
    public function withKeptReads(EpisodeOrderReviewRow $row): EpisodeOrderReviewRow
    {
        if ($row->keptReads === []) {
            return $row;
        }
        $read = new HeldEpisodesRead();
        $kept = [];
        foreach ($row->usedBy as $user) {
            $connection = in_array($user->connectionId, $row->keptReads, true) && $user->connectionKey !== '' ? $this->keptConnection($user->connectionKey) : null;
            $shows = $connection === null ? null : $this->keptShows($connection, $row->titleId, $read);
            if ($shows !== null) {
                $kept[$user->connectionId] = $shows;
            }
        }

        return $row->withKeptShows($kept);
    }

    /**
     * What the server shows of each file of the series now, from the read the dialog kept alone, so
     * the server is asked nothing: the server's episodes of the series, each judged against the
     * episode Tabularr knows its file holds, as a plan that lists no order. Null when no read of the
     * series is kept, or the kept read lacks the server's episodes. A connection without an address
     * or a key still counts, because nothing is asked of its server. With `$read` the episodes the
     * series' files hold are read once for the request that made it.
     */
    public function keptShownNow(Connection $connection, int $titleId, ?HeldEpisodesRead $read = null): ?EpisodeOrderPlan
    {
        $server = $this->servers->forKeptRead($connection);
        $targets = $server === null ? null : $this->targets->targets($connection, [$titleId])->log($this->resultHandler, __METHOD__);
        $target = $targets !== null && $targets->isSuccess() ? $targets->getValue()[0] ?? null : null;
        $rowId = $this->connections->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
        $kept = $target === null || $rowId->isFailure() ? null : $this->kept->find($rowId->getValue(), $titleId)->log($this->resultHandler, __METHOD__);
        $keptRead = $kept !== null && $kept->isSuccess() ? $kept->getValue() : null;
        if ($server === null || $target === null || $keptRead === null || $rowId->isFailure()) {
            return null;
        }
        $orders = $this->servers->kept($server, $this->kept, $this->resultHandler, $rowId->getValue(), $keptRead, time(), keptOnly: true);
        $through = $this->servers->through($server, $orders);
        $shows = $this->planner->shows($through, $target)->log($this->resultHandler, __METHOD__);
        $plan = $shows->isFailure() ? null : $this->planner->shownNow($through, $target, $shows->getValue(), $read)->log($this->resultHandler, __METHOD__);

        return $plan === null || $plan->isFailure() || $orders->lacked() ? null : $plan->getValue();
    }

    /**
     * What is kept of these series, by title id.
     *
     * @param list<int> $titleIds
     * @return array<int, KeptOrderState>
     */
    private function keptStates(Connection $connection, array $titleIds): array
    {
        $rowId = $this->connections->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
        $states = $rowId->isFailure() || $titleIds === [] ? null : $this->kept->states($rowId->getValue(), $titleIds)->log($this->resultHandler, __METHOD__);

        return $states !== null && $states->isSuccess() ? $states->getValue() : [];
    }

    /**
     * What the dialog drew of each of these series in the order `$wish` asks for, kept from an
     * earlier open, by title id, for the series on the pages it does not show. A series has none
     * when it has no kept read, was never drawn in that order, or was drawn under another best fit
     * than the one Tabularr counts now, see {@see OrderTarget::summaryKey()}.
     *
     * @param list<OrderTarget> $targets
     * @return array<int, KeptOrderSummary>
     */
    public function keptSummaries(Connection $connection, array $targets, string $wish): array
    {
        $summaries = [];
        $states = $this->keptStates($connection, array_map(static fn(OrderTarget $target): int => $target->titleId, $targets));
        foreach ($targets as $target) {
            $summary = $states[$target->titleId]->summaries[$target->summaryKey($wish)] ?? null;
            if ($summary !== null) {
                $summaries[$target->titleId] = $summary;
            }
        }

        return $summaries;
    }

    /**
     * Compares the kept reads of these series with what Plex answers now, and forgets each one that
     * no longer holds: the server at the address is another one, a show changed or went away, or a
     * show in another library joined the series or left it. It asks Plex for
     * the server's id and the fingerprints of every show it kept and every show Tabularr names for
     * the series now in one request per fifty, and asks nothing for series without a kept read.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>> the series whose kept read was forgotten
     */
    public function check(Connection $connection, array $titleIds): Result
    {
        $rowId = $this->connections->getIdByConfigKey($connection->id);
        if ($rowId->isFailure()) {
            return $rowId;
        }
        $states = $titleIds === [] ? Result::successWithArray([], '', LogLevel::Debug) : $this->kept->states($rowId->getValue(), $titleIds);
        if ($states->isFailure()) {
            return $states;
        }
        $server = $this->servers->create($connection);
        if ($states->getValue() === [] || $server === null) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $identified = $this->servers->identified($server);
        if ($identified->isFailure()) {
            return $identified;
        }
        $targets = $this->targets->targets($connection, array_keys($states->getValue()));
        if ($targets->isFailure()) {
            return $targets;
        }
        $named = [];
        foreach ($targets->getValue() as $target) {
            $named[$target->titleId] = $target->remoteIds;
        }
        $remoteIds = array_values(array_unique(array_merge(...array_values(array_map(static fn(KeptOrderState $state): array => $state->remoteIds, $states->getValue())), ...array_values($named))));
        $fingerprints = $server->orders->fingerprints($connection, $server->baseUrl, $remoteIds);
        if ($fingerprints->isFailure()) {
            return $fingerprints;
        }
        $changed = [];
        foreach ($states->getValue() as $titleId => $state) {
            $now = array_intersect_key($fingerprints->getValue(), array_flip($state->remoteIds));
            // The shows Plex holds of the series now, by the IDs Tabularr names for it, which a read
            // that holds asked for and got, so a show in another library that joined or left the
            // series reads it again.
            $held = array_keys(array_intersect_key($fingerprints->getValue(), array_flip($named[$titleId] ?? [])));
            sort($held, SORT_STRING);
            $kept = $state->remoteIds;
            sort($kept, SORT_STRING);
            if ($state->serverId !== $identified->getValue()->id
                || array_map(strval(...), $held) !== $kept
                || count($now) !== count($state->remoteIds)
                || KeptOrderRead::fingerprintOf($now) !== $state->fingerprint) {
                $changed[] = $titleId;
            }
        }
        $forgotten = $this->kept->forget($rowId->getValue(), $changed);

        return $forgotten->isFailure() ? $forgotten : Result::successWithArray($changed, '', LogLevel::Debug);
    }

    /**
     * Forgets the kept reads of these series, so the dialog reads them from Plex again.
     *
     * @param list<int> $titleIds
     * @return Result<int> how many were forgotten
     */
    public function forget(Connection $connection, array $titleIds): Result
    {
        return $this->refresher->forget($connection, $titleIds);
    }

    /**
     * One series of a round: its kept read where it holds what is asked, Plex otherwise. What Plex
     * answered is kept for the next open, with the dialog's summary of the order asked for.
     *
     * @param bool $keptOnly Whether only the kept read may answer, which leaves the series out, as null, when it lacks something.
     * @return Result<OrderPreview>|null
     */
    private function readOne(SetEpisodeOrderRound $round, OrderServer $plain, OrderTarget $target, ?OrderWish $wish, ?KeptOrderRead $kept, bool $keptOnly = false): ?Result
    {
        $started = $this->clock->now();
        $orders = $this->servers->kept($plain, $this->kept, $this->resultHandler, $round->rowId, $kept, $round->now, $keptOnly);
        $timed = $this->servers->timed($orders, $this->clock);
        $server = $this->servers->through($plain, $timed);
        $shows = $this->planner->shows($server, $target)->log($this->resultHandler, __METHOD__);
        if ($shows->isFailure()) {
            $why = !$keptOnly && $shows->isInvalidArgumentFailure() ? $this->heldBack($round, $plain, $target) : null;
            $preview = new OrderPreview($target->titleId, $target->name, [], null, $why ?? $this->notReadOf($round, $plain, $shows), null, server: $plain->typeLabel(), refused: $shows->isInvalidArgumentFailure());

            return $orders->lacked() ? null : Result::successWithObject($preview, '', LogLevel::Debug);
        }
        $orderId = null;
        $problem = '';
        $refused = false;
        if ($wish !== null) {
            $change = $wish->kind === OrderWishKind::Undo ? $this->change($round, $plain, $shows->getValue()[0]->guid) : Result::successWithArray([null, false], '', LogLevel::Debug);
            if ($change->isFailure()) {
                return $change;
            }
            // A refusal is what the row says, and a group may hold a hundred of them.
            [$found, $elsewhere] = $change->getValue();
            $resolved = $this->planner->resolve($target, $shows->getValue(), $wish, $found, $elsewhere, $plain->name())->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
            $orderId = $resolved->isSuccess() ? $resolved->getValue() : null;
            $problem = $resolved->isFailure() ? ReaderMessage::of($resolved) : '';
            $refused = $resolved->isInvalidArgumentFailure();
        }
        $planned = $this->clock->now();
        $preview = $this->preview($server, $target, $shows->getValue(), $orderId, $problem, $orders->readAt(), $orders->isKept(), $refused);
        $planMs = ($this->clock->now() - $planned) * 1000;
        if ($orders->lacked()) {
            return null;
        }
        $this->logger->debug(sprintf(
            NameMark::fromStars('*Set Episode Order in Media Servers* read %s in %d ms%s: the series %d ms, its episodes %d ms, the order %d ms for %d seasons, the rest of the plan %d ms.'),
            LogText::name($target->name),
            ($this->clock->now() - $started) * 1000,
            $orders->isKept() ? ', from its kept read' : '',
            $timed->spent('shows'),
            $timed->spent('episodes'),
            $timed->spent('inOrder'),
            $timed->seasons(),
            $planMs - $timed->spent('episodes') - $timed->spent('inOrder'),
        ), LogCategory::forClass(self::class));
        if ($orders->askedTheServer()) {
            $serverId = $kept->serverId ?? $this->serverId($round, $plain);
            if ($serverId !== '') {
                $this->kept->keep($round->rowId, $target->titleId, new KeptOrderRead($serverId, $orders->readAt(), $shows->getValue(), $orders->episodesRead()))->log($this->resultHandler, __METHOD__);
                // A server that gave no answer since files of the series were renamed answered this read, so its owed read follows now.
                $this->owedReads->readAnsweredNow($round->rowId, $target->titleId, DbClock::fromTimestamp($orders->readAt()), DbClock::now())->log($this->resultHandler, __METHOD__);
            }
        }
        $this->kept->summarize($round->rowId, $target->titleId, $orders->readAt(), $target->summaryKey($wish?->toString() ?? ''), $preview->summary())->log($this->resultHandler, __METHOD__);

        return Result::successWithObject($preview, '', LogLevel::Debug);
    }

    /**
     * Why a series refused because its item moved to another GUID of the same agent is refused, by
     * the test a sync takes a new GUID by, which reads the list of the item's order from the server,
     * see {@see SameShowCheck::dialogSentence()}. Only a read a person asked for makes it, and it
     * writes nothing of the series. A card, which asks the server nothing, says what the refusal of
     * {@see EpisodeOrderPlanner::shows()} says. Null for a refusal of another kind, or where the
     * server's items cannot be read.
     */
    private function heldBack(SetEpisodeOrderRound $round, OrderServer $server, OrderTarget $target): ?string
    {
        $shows = $server->orders->shows($server->connection, $server->baseUrl, $target->remoteIds)->log($this->resultHandler, __METHOD__);

        return $shows->isFailure() ? null : $this->sameShow->dialogSentence($round->rowId, $server, $target, $shows->getValue());
    }

    /**
     * What a series whose read failed says. A read the server did not answer, or answered with a
     * refusal, names the connection and why, as Look for New Orders does, and the round asks the
     * server nothing more. Any other failure is the read's own.
     *
     * @param Result<mixed> $shows
     */
    private function notReadOf(SetEpisodeOrderRound $round, OrderServer $server, Result $shows): string
    {
        $failure = ConnectionFailure::of($shows);
        if ($failure === null || $this->reach === null) {
            return ReaderMessage::of($shows);
        }
        $notRead = $this->reach->notRead();
        $notRead->failed($server->connection, $failure);
        $round->notRead = $notRead->sentences(self::NOT_READ, self::NOT_READ);

        return $round->notRead;
    }

    /** The server's own id, asked once a round, '' when it did not answer. */
    private function serverId(SetEpisodeOrderRound $round, OrderServer $server): string
    {
        if ($round->serverId === null) {
            $identified = $this->servers->identified($server)->log($this->resultHandler, __METHOD__);
            $round->serverId = $identified->isSuccess() ? $identified->getValue()->id : '';
        }

        return $round->serverId ?? '';
    }

    /**
     * The change Undo takes back of a show on the server the connection reaches now, and whether the
     * connection keeps one of another server's instead.
     *
     * @return Result<array{OrderChange|null, bool}>
     */
    private function change(SetEpisodeOrderRound $round, OrderServer $server, string $guid): Result
    {
        $id = $this->serverId($round, $server);
        if ($id === '') {
            return Result::dependencyFailure(LogText::name($server->connection->name) . ' did not answer.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $adopted = $this->changes->adopt($round->rowId, $id)->log($this->resultHandler, __METHOD__);
        $change = $adopted->isFailure() ? $adopted : $this->changes->find($round->rowId, $id, $guid);
        if ($change->isFailure()) {
            return $change;
        }
        $elsewhere = $change->getValue() === null ? $this->changes->elsewhere($round->rowId, $id, $guid) : Result::successWithInt(0, '', LogLevel::Debug);

        return $elsewhere->isFailure() ? $elsewhere : Result::successWithArray([$change->getValue(), $elsewhere->getValue() > 0], '', LogLevel::Debug);
    }

    /**
     * Asks Plex to fetch the series' metadata again, which is when it adds the orders TMDB offers
     * for it, and forgets the series' kept read.
     *
     * @return Result<null>
     */
    public function refresh(Connection $connection, int $titleId): Result
    {
        return $this->refresher->refresh($connection, $titleId);
    }

    /**
     * @param non-empty-list<ServerShow> $shows
     * @param int $readAt When Plex was asked about the series.
     * @param bool $kept Whether the answer is a kept read of an earlier open. A read of the server
     *                   now plans a Jellyfin or Emby series from the provider's order as the provider
     *                   lists it now, see {@see EpisodeOrderPlanner::plan()}, and a kept read from the
     *                   copy that read fetched, so drawing a kept read asks no provider.
     * @param bool $refused Whether `$problem` is the planner's refusal of the wish, which the plan's own refusal replaces.
     */
    private function preview(OrderServer $server, OrderTarget $target, array $shows, ?string $orderId, string $problem, int $readAt, bool $kept, bool $refused = false): OrderPreview
    {
        $plan = null;
        if ($orderId !== null) {
            $planned = $this->planner->plan($server, $target, $shows, $orderId, fresh: !$kept)->log($this->resultHandler, __METHOD__);
            $plan = $planned->isSuccess() ? $planned->getValue() : null;
            $problem = $planned->isFailure() ? ReaderMessage::of($planned) : $problem;
            $refused = $planned->isFailure() ? $planned->isInvalidArgumentFailure() : $refused;
        }
        $lines = $this->review->linesFor($target->titleId)->log($this->resultHandler, __METHOD__);
        // Jellyfin and Emby list kinds of order rather than TMDB's groups, so the closest order is the one of their list that names it.
        $byFile = $shows[0]->numbersByFile;
        $bestId = $this->planner->bestOf($target, $byFile ? $shows[0] : null);
        // A TMDB order Plex does not list is one of TMDB's groups, which Plex lists after a refresh, so the
        // line is the TMDB order the planner calls closest, which comes before TVDB's lines of the same kind.
        $wish = $bestId === '' || $target->provider() !== ExternalIdScheme::Tmdb ? '' : OrderWish::forOrder($bestId)->toString();
        $best = $wish === '' ? null : array_find($lines->isSuccess() ? $lines->getValue() : [], static fn(EpisodeOrderLine $line): bool => $line->plexWish(ExternalIdScheme::Tmdb) === $wish);
        $fits = $best?->score !== null && $best->score->fits();
        $shows = array_map(static fn(ServerShow $show): ServerShow => $show->withKnownNames(self::groupNames($lines->isSuccess() ? $lines->getValue() : [])), $shows);

        return new OrderPreview(
            $target->titleId,
            $target->name,
            $shows,
            $orderId,
            $problem,
            $plan,
            $fits && $bestId !== '' && !$shows[0]->offers($bestId) ? $best->label : '',
            !$byFile && str_starts_with($bestId, ServerShow::GROUP_PREFIX) && !$shows[0]->offersGroups(),
            $readAt,
            $kept,
            $server->typeLabel(),
            $target->goesOn(),
            $refused && $problem !== '',
        );
    }

    /**
     * The name a card's season table gives each TMDB episode group of the series, by the id a server
     * gives the group, so the dialog names a group the server lists without a name, or no longer
     * lists, as the card does. TMDB's lines come before TVDB's, so the first line of an id names it.
     *
     * @param list<EpisodeOrderLine> $lines
     * @return array<string, string>
     */
    private static function groupNames(array $lines): array
    {
        $names = [];
        foreach ($lines as $line) {
            $id = $line->plexOrderId(ExternalIdScheme::Tmdb);
            if (str_starts_with($id, ServerShow::GROUP_PREFIX)) {
                $names[$id] ??= $line->name();
            }
        }

        return $names;
    }
}
