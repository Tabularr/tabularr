<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlanner;
use App\MediaServer\EpisodeOrders\KeptOrderRead;
use App\MediaServer\EpisodeOrders\KeptOrderRepository;
use App\MediaServer\EpisodeOrders\KeptOrderState;
use App\MediaServer\EpisodeOrders\KeptOrderSummary;
use App\MediaServer\EpisodeOrders\OrderChange;
use App\MediaServer\EpisodeOrders\OrderChangeRepository;
use App\MediaServer\EpisodeOrders\OrderMarkReader;
use App\MediaServer\EpisodeOrders\OrderMarks;
use App\MediaServer\EpisodeOrders\OrderServer;
use App\MediaServer\EpisodeOrders\OrderServerFactory;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\MediaServer\EpisodeOrders\OrderTargetRepository;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\MediaServer\EpisodeOrders\OrderWishKind;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\TimedShowOrders;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchAccount;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\OrderPreview;

/**
 * What the Set Episode Order in Plex dialog shows of each series. It asks Plex and changes nothing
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
        private readonly OrderMarkReader $markReader,
        private readonly ConnectionRepository $connections,
        private readonly EpisodeOrderReview $review,
        private readonly KeptOrderRepository $kept,
        private readonly ResultHandler $resultHandler,
        private readonly MonotonicClock $clock,
        private readonly LoggerInterface $logger,
    ) {}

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
     * holds and from Plex otherwise.
     *
     * @return Result<OrderPreview>
     */
    public function read(Connection $connection, int $titleId, ?OrderWish $wish): Result
    {
        $read = $this->readMany($connection, [$titleId => $wish]);

        return $read->isFailure() ? $read : $read->getValue()[$titleId];
    }

    /**
     * Several series, each in the order asked for it, by title id. They share one reading of the
     * server's accounts, which Plex answers through plex.tv in about a second. With `$keptOnly` a
     * series is drawn from its kept read alone, and one whose kept read lacks something the order
     * asked for needs, such as the listing of that order or the watch marks, is left out, so Plex
     * and its metadata service are asked nothing.
     *
     * @param array<int, OrderWish|null> $wishes by title id
     * @return Result<array<int, Result<OrderPreview>>>
     */
    public function readMany(Connection $connection, array $wishes, bool $keptOnly = false): Result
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
        $round = new SetEpisodeOrderRound($rowId->getValue(), time());
        $previews = [];
        foreach ($wishes as $titleId => $wish) {
            $target = $byTitle[$titleId] ?? null;
            if ($server === null || $target === null) {
                $previews[$titleId] = Result::invalidArgumentFailure($connection->name . ' does not hold this series.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
                continue;
            }
            $kept = $this->kept->find($round->rowId, $titleId)->log($this->resultHandler, __METHOD__);
            $keptRead = $kept->isSuccess() ? $kept->getValue() : null;
            if ($keptOnly && $keptRead === null) {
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
     * no longer holds: the server at the address is another one, a show changed or went away, a show
     * in another library joined the series or left it, or an account came or went. It asks Plex for
     * the server's id, the fingerprints of every show it kept and every show Tabularr names for the
     * series now in one request per fifty, and the accounts when a read holds watch marks, and asks
     * nothing for series without a kept read.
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
        $accounts = null;
        if (array_any($states->getValue(), static fn(KeptOrderState $state): bool => $state->accounts !== null)) {
            $listed = $this->markReader->accounts($server);
            if ($listed->isFailure()) {
                return $listed;
            }
            $accounts = OrderMarkReader::accountIds($listed->getValue());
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
                || KeptOrderRead::fingerprintOf($now) !== $state->fingerprint
                || ($state->accounts !== null && $accounts !== null && $state->accounts !== $accounts)) {
                $changed[] = $titleId;
            }
        }
        $forgotten = $this->kept->forget($rowId->getValue(), $changed);

        return $forgotten->isFailure() ? $forgotten : Result::successWithArray($changed, '', LogLevel::Debug);
    }

    /**
     * Forgets the kept reads of these series and the server's kept list of accounts, so the dialog
     * reads them from Plex again.
     *
     * @param list<int> $titleIds
     * @return Result<int> how many were forgotten
     */
    public function forget(Connection $connection, array $titleIds): Result
    {
        $this->markReader->forgetAccounts($connection);
        $rowId = $this->connections->getIdByConfigKey($connection->id);

        return $rowId->isFailure() ? $rowId : $this->kept->forget($rowId->getValue(), $titleIds);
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
            return $orders->lacked() ? null : Result::successWithObject(new OrderPreview($target->titleId, $target->name, [], null, ReaderMessage::of($shows), null, null), '', LogLevel::Debug);
        }
        $orderId = null;
        $problem = '';
        if ($wish !== null) {
            $change = $wish->kind === OrderWishKind::Undo ? $this->change($round, $plain, $shows->getValue()[0]->guid) : Result::successWithArray([null, false], '', LogLevel::Debug);
            if ($change->isFailure()) {
                return $change;
            }
            // A refusal is what the row says, and a group may hold a hundred of them.
            [$found, $elsewhere] = $change->getValue();
            $resolved = $this->planner->resolve($target, $shows->getValue(), $wish, $found, $elsewhere)->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
            $orderId = $resolved->isSuccess() ? $resolved->getValue() : null;
            $problem = $resolved->isFailure() ? ReaderMessage::of($resolved) : '';
        }
        $marks = $kept?->marks;
        $accounts = $kept?->accounts;
        $marksLacked = false;
        $marksMs = 0.0;
        $accountCount = 0;
        $planned = $this->clock->now();
        $preview = $this->preview($server, $target, $shows->getValue(), $orderId, $problem, function () use ($round, $server, $shows, $keptOnly, &$marks, &$accounts, &$marksLacked, &$marksMs, &$accountCount): ?OrderMarks {
            if ($marks !== null) {
                return $marks;
            }
            if ($keptOnly) {
                $marksLacked = true;

                return null;
            }
            $began = $this->clock->now();
            $listed = $round->accounts ??= $this->markReader->accounts($server)->log($this->resultHandler, __METHOD__);
            $read = $listed->isFailure() ? $listed : $this->markReader->read($server, $shows->getValue(), $listed->getValue())->log($this->resultHandler, __METHOD__);
            $marksMs = ($this->clock->now() - $began) * 1000;
            $accountCount = $listed->isSuccess() ? count($listed->getValue()->accounts) : 0;
            if ($read->isSuccess() && $listed->isSuccess()) {
                $marks = $read->getValue();
                $accounts = OrderMarkReader::accountIds($listed->getValue());
            }

            return $read->isSuccess() ? $read->getValue() : null;
        }, $orders->readAt(), $orders->isKept());
        $planMs = ($this->clock->now() - $planned) * 1000 - $marksMs;
        if ($orders->lacked() || $marksLacked) {
            return null;
        }
        $this->logger->debug(sprintf(
            'Set Episode Order in Plex read %s in %d ms%s: the series %d ms, its episodes %d ms, the order %d ms for %d seasons, the rest of the plan %d ms, the watch history %d ms for %d accounts.',
            $target->name,
            ($this->clock->now() - $started) * 1000,
            $orders->isKept() ? ', from its kept read' : '',
            $timed->spent('shows'),
            $timed->spent('episodes'),
            $timed->spent('inOrder'),
            $timed->seasons(),
            $planMs - $timed->spent('episodes') - $timed->spent('inOrder'),
            $marksMs,
            $accountCount,
        ), LogCategory::forClass(self::class));
        if ($orders->askedTheServer() || ($marks !== null && $kept?->marks === null)) {
            $serverId = $kept->serverId ?? $this->serverId($round, $plain);
            if ($serverId !== '') {
                $this->kept->keep($round->rowId, $target->titleId, new KeptOrderRead($serverId, $orders->readAt(), $shows->getValue(), $orders->episodesRead(), $marks, $marks === null ? null : $accounts))->log($this->resultHandler, __METHOD__);
            }
        }
        $this->kept->summarize($round->rowId, $target->titleId, $orders->readAt(), $target->summaryKey($wish?->toString() ?? ''), $preview->summary())->log($this->resultHandler, __METHOD__);

        return Result::successWithObject($preview, '', LogLevel::Debug);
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
            return Result::dependencyFailure('Plex did not answer.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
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
     * The accounts of a server whose marks can be put back, and those that cannot. The dialog asks
     * once at each open, so they are listed anew and kept for the other requests of the open.
     *
     * @return Result<array{names: list<string>, unread: list<UnreadWatchAccount>}>
     */
    public function accounts(Connection $connection): Result
    {
        $server = $this->servers->create($connection);
        if ($server === null) {
            return Result::successWithArray(['names' => [], 'unread' => []], '', LogLevel::Debug);
        }
        $accounts = $this->markReader->accounts($server, fresh: true);

        return $accounts->isFailure() ? $accounts : Result::successWithArray([
            'names'  => array_map(static fn(WatchAccount $account): string => $account->name, $accounts->getValue()->accounts),
            'unread' => $accounts->getValue()->unread,
        ], '', LogLevel::Debug);
    }

    /**
     * Asks Plex to fetch the series' metadata again, which is when it adds the orders TMDB offers
     * for it, and forgets the series' kept read.
     *
     * @return Result<null>
     */
    public function refresh(Connection $connection, int $titleId): Result
    {
        $server = $this->servers->create($connection);
        $targets = $this->targets->targets($connection, [$titleId]);
        if ($targets->isFailure()) {
            return $targets;
        }
        $target = $targets->getValue()[0] ?? null;
        if ($server === null || $target === null) {
            return Result::invalidArgumentFailure($connection->name . ' does not hold this series.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $shows = $this->planner->shows($server, $target);
        if ($shows->isFailure()) {
            return $shows;
        }
        $asked = $server->orders->refresh($connection, $server->baseUrl, $shows->getValue()[0]);
        if ($asked->isFailure()) {
            return $asked;
        }
        $forgotten = $this->forget($connection, [$titleId]);

        return $forgotten->isFailure() ? $forgotten : Result::success('', LogLevel::Debug);
    }

    /**
     * @param non-empty-list<ServerShow> $shows
     * @param \Closure(): (OrderMarks|null) $marksOf reads the watch marks, when the change needs them
     * @param int $readAt When Plex was asked about the series.
     * @param bool $kept Whether the watch marks are those of a kept read.
     */
    private function preview(OrderServer $server, OrderTarget $target, array $shows, ?string $orderId, string $problem, \Closure $marksOf, int $readAt, bool $kept): OrderPreview
    {
        $plan = null;
        $marks = null;
        if ($orderId !== null) {
            $planned = $this->planner->plan($server, $target, $shows, $orderId)->log($this->resultHandler, __METHOD__);
            $plan = $planned->isSuccess() ? $planned->getValue() : null;
            $problem = $planned->isFailure() ? ReaderMessage::of($planned) : $problem;
            $marks = $plan === null || $plan->isSame() ? null : $marksOf();
        }
        $lines = $this->review->linesFor($target->titleId)->log($this->resultHandler, __METHOD__);
        $best = array_find($lines->isSuccess() ? $lines->getValue() : [], static fn(EpisodeOrderLine $line): bool => $line->best);
        $bestId = $this->planner->bestOf($target);
        $fits = $best?->score !== null && $best->score->fits();

        return new OrderPreview(
            $target->titleId,
            $target->name,
            $shows,
            $orderId,
            $problem,
            $plan,
            $marks,
            $fits && $bestId !== '' && !$shows[0]->offers($bestId) ? $best->label : '',
            str_starts_with($bestId, ServerShow::GROUP_PREFIX) && !$shows[0]->offersGroups(),
            $readAt,
            $kept,
        );
    }
}
