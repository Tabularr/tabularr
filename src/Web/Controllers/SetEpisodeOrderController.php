<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CsvWriter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\OrderServer;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\MediaServer\EpisodeOrders\OrderWishKind;
use App\MediaServer\Plexmatch\PlexmatchSharedFolder;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\LookForNewOrdersSystemTask;
use App\Tasks\System\SetEpisodeOrderSystemTask;
use App\Web\Config\Icon;
use App\Web\Http\ApiResponder;
use App\Web\Http\ContentDisposition;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeServerShows;
use App\Web\Presenters\OrderPrediction;
use App\Web\Presenters\OrderPreview;
use App\Web\Presenters\ServerShowsRightSentence;
use App\Web\Presenters\ServerShowsWrongRow;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\SetEpisodeOrderPreview;
use App\Web\Services\TitleModalArt;
use App\Web\Templating\ViewRenderer;

/**
 * The Set Episode Order, Pin to TVDB, and Undo Episode Order dialogs, each on one media server, such
 * as Set Episode Order in Jellyfin. A dialog reads the server and starts a task, and the task alone changes anything. None of these routes is public.
 */
final class SetEpisodeOrderController
{
    /** The dialogs, by the order a series is asked to follow when one opens. */
    public const string SET = 'set';

    public const string PIN = 'pin';

    public const string UNDO = 'undo';

    /** What the dialog for several series can ask of each. */
    private const array WISHES = ['best', 'order:tmdbAiring', 'pin', 'library'];

    public function __construct(
        private readonly SetEpisodeOrderPreview $preview,
        private readonly EpisodeOrderReview $review,
        private readonly ViewRenderer $viewRenderer,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
        private readonly TitleModalArt $titleArt,
        private readonly DateFormatterFactory $dates,
        private readonly LoggerInterface $logger,
        private readonly PlexmatchSharedFolder $sharedHints,
    ) {}

    /** POST /partials/set-episode-order, a dialog for the series or the Metadata Matches group named. */
    public function dialog(Request $request): Response
    {
        $mode = $request->getStringInput('mode');
        $mode = in_array($mode, [self::PIN, self::UNDO], true) ? $mode : self::SET;
        $group = EpisodeOrderGroup::tryFrom($request->getStringInput('group'));
        $titleIds = Cast::toUniquePositiveIntList(explode(',', $request->getStringInput('titles')));
        if ($group !== null) {
            $listed = $this->review->titleIds($group)->log($this->resultHandler, __METHOD__);
            if ($listed->isFailure()) {
                return Response::html(self::errorLine('The group could not be read.'), 500);
            }
            $titleIds = $listed->getValue();
        }
        $connections = $this->preview->connections($titleIds);
        $connection = $this->chosenConnection($connections, $request);
        $targets = $connection === null ? [] : $this->targets($connection, $titleIds);
        // Edit Options on a dry run names the order each series was to follow, which the dialog
        // opens on, and an order every series shares is the dialog's own.
        $wishes = self::wishesOf($request->getStringInput('wishes'));
        $shared = array_values(array_unique($wishes));
        // The dialog opens only to change an order, so it never opens on the order the server shows
        // now, and what the server shows wrong has a dialog of its own.
        $asked = OrderWish::of(count($shared) === 1 ? $shared[0] : $request->getStringInput('wish'));
        $wish = ($asked?->kind === OrderWishKind::Now ? null : $asked)?->toString() ?? self::defaultWish($mode, $targets);
        $kept = $connection !== null && count($targets) > 1 ? $this->preview->keptSummaries($connection, $targets, $wish) : [];

        return Response::html($this->viewRenderer->render('partials/set-episode-order/dialog.php', [
            'mode'        => $mode,
            'group'       => $group,
            'titleIds'    => $titleIds,
            'connections' => $connections,
            'connection'  => $connection,
            'targets'     => $targets,
            'art'         => count($targets) === 1 && $connection !== null ? $this->titleArt->forTitle($targets[0]->titleId, facts: [$connection->name]) : null,
            'wish'        => $wish,
            'wishes'      => $wishes,
            'preserve'    => $request->getStringInput('preserve') !== '0',
            'kept'        => $kept,
            'checked'     => Cast::toUniquePositiveIntList(explode(',', $request->getStringInput('checked'))),
            'pageSize'    => SettingsRegistry::SET_EPISODE_ORDER_PAGE_SIZE,
            'refusal'      => $connection === null || $connection->allows(ConnectionChange::EpisodeOrders) ? '' : ConnectionChange::EpisodeOrders->isOffIn($connection),
            'putBackNote'  => $connection === null || $connection->allows(ConnectionChange::WatchHistory) ? '' : ConnectionChange::WatchHistory->isOffIn($connection),
            'putBackPlace' => $connection === null ? '' : ConnectionChange::WatchHistory->turnOnIn($connection),
            'dates'        => $this->dates->forBrowser((string) $request->getHeader('Accept-Language', '')),
        ]));
    }

    /**
     * The media server the dialog shows: the one named by its connection key, or by its row id as
     * Edit Options on a dry run names it, else the first that holds a series of these.
     *
     * @param list<Connection> $connections
     */
    private function chosenConnection(array $connections, Request $request): ?Connection
    {
        $key = $request->getStringInput('connection');
        $rowId = $request->getIntInput('connection_row');
        $named = array_find($connections, function (Connection $of) use ($key, $rowId): bool {
            if ($key !== '') {
                return $of->id === $key;
            }
            if ($rowId < 1) {
                return false;
            }
            $row = $this->preview->rowId($of)->log($this->resultHandler, __METHOD__);

            return $row->isSuccess() && $row->getValue() === $rowId;
        });

        return $named ?? $connections[0] ?? null;
    }

    /**
     * The order each series is to follow, by title id, from "123=order:tvdbDvd,456=best", which
     * Edit Options on a dry run sends from the run's series. A pair whose order is not one the
     * dialog knows is left out, and so is the order the server shows now.
     *
     * @return array<int, string>
     */
    public static function wishesOf(string $text): array
    {
        $wishes = [];
        foreach (explode(',', $text) as $pair) {
            [$id, $wish] = array_pad(explode('=', trim($pair), 2), 2, '');
            $order = OrderWish::of($wish);
            if ((int) $id > 0 && $order !== null && $order->kind !== OrderWishKind::Now) {
                $wishes[(int) $id] = $order->toString();
            }
        }

        return $wishes;
    }

    /**
     * The order a dialog opened without one asks for: Pin and Undo their own, several series the
     * Closest order of each, and one series its Closest order where Tabularr counted one, so the
     * dialog opens on Choose only for a series with no counted order.
     *
     * @param list<OrderTarget> $targets
     */
    public static function defaultWish(string $mode, array $targets): string
    {
        return match ($mode) {
            self::PIN  => OrderWishKind::Pin->value,
            self::UNDO => OrderWishKind::Undo->value,
            default    => count($targets) > 1 || ($targets[0]->bestOrder ?? '') !== '' ? OrderWishKind::Best->value : '',
        };
    }

    /**
     * GET /partials/title/{id}/set-episode-order, one series in the order chosen.
     */
    public function series(Request $request): Response
    {
        $read = $this->read($request)->log($this->resultHandler, __METHOD__);
        $row = $request->getBoolQuery('row');
        $key = $request->getStringQuery('connection');
        $connection = $this->preview->connection($key);
        $dates = $this->dates->forBrowser((string) $request->getHeader('Accept-Language', ''));
        $preview = $read->isSuccess() ? $read->getValue() : new OrderPreview($request->getRouteId() ?? 0, '', [], null, ReaderMessage::of($read), null);

        return Response::html($this->viewRenderer->render($row ? 'partials/set-episode-order/row.php' : 'partials/set-episode-order/series.php', [
            'preview'       => $preview,
            'mode'          => $request->getStringQuery('mode'),
            'connection'    => $key,
            'serverName'    => $connection->name ?? $preview->server,
            'allowed'       => $connection?->allows(ConnectionChange::EpisodeOrders) ?? false,
            'dateFormatter' => $dates,
            'now'           => time(),
            'hintsElsewhere' => $row || $connection === null ? null : $this->hintsElsewhere($preview, $connection),
            'fetchOrders'   => !$row && $this->ordersUnfetched($preview),
            // One series' strip holds the Media Server menu, which lists the servers that hold the series.
            'connections'   => $row ? [] : $this->preview->connections([$preview->titleId]),
        ]));
    }

    /**
     * Whether the series' other orders were never fetched where the dialog cannot list the episodes
     * of the order on a server that takes each episode's number from its file, which lists only the
     * orders Tabularr stores. The dialog then offers the fetch the series' card offers as Fetch
     * Other Orders, which runs only when a person presses it.
     */
    private function ordersUnfetched(OrderPreview $preview): bool
    {
        if ($preview->problem === '' || $preview->plan !== null || !($preview->shows[0] ?? null)?->numbersByFile) {
            return false;
        }
        $found = $this->review->rowFor($preview->titleId)->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() && $found->getValue()?->canFetchOrders === true;
    }

    /**
     * POST /ui/title/{id}/set-episode-order/fetch-orders, the fetch Fetch Other Orders on the series'
     * card makes: every order TMDB and TVDB offer for this one series, fetched and counted. The
     * dialog's button asks it when a person presses it, and the dialog then reads the series again.
     */
    public function fetchOrders(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            $this->logger->notice(NameMark::fromStars('*Set Episode Order* fetched no orders: the request named no series.'), LogCategory::forClass(self::class));

            return ApiResponder::error('That series is no longer in the library.', 422, 'invalid_argument');
        }
        $done = $this->review->fetchOrders($titleId)->log($this->resultHandler, __METHOD__);

        return $done->isFailure()
            ? ApiResponder::error(ReaderMessage::of($done), 502, 'dependency_failure')
            : ApiResponder::ok(['message' => 'Tabularr fetched the other orders of this series from ' . ListWords::joined($done->getValue()) . '.']);
    }

    /**
     * The other Plex servers that read the series' folder and show it in the order of the hints
     * Tabularr wrote, which setting the order the dialog shows empties, with how many files the hints
     * number, or null where none would be left showing files wrong. A failed read only leaves the
     * dialog without the warning, so it is logged.
     *
     * @return array{servers: list<string>, files: int}|null
     */
    private function hintsElsewhere(OrderPreview $preview, Connection $connection): ?array
    {
        if ($preview->orderId === null || !$preview->canBeSet()) {
            return null;
        }
        $found = $this->sharedHints->leftWrong($preview->titleId, $connection->id, $connection->type, $preview->orderId)->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() && $found->getValue()['servers'] !== [] ? $found->getValue() : null;
    }

    /**
     * The series' Episode Matching row, read once for the dialog of the files a server shows wrong,
     * or null where it could not be read, which only leaves out what the row adds to the dialog.
     */
    private function reviewRow(int $titleId): ?EpisodeOrderReviewRow
    {
        $found = $this->review->rowFor($titleId)->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() ? $found->getValue() : null;
    }

    /**
     * The sentence that says what has the server show its wrong files as the right episode, read
     * from the series' Episode Matching row where the server shows some files wrong now, else ''.
     */
    private function rightSentence(OrderPreview $preview, ?EpisodeOrderReviewRow $row, string $connection, DateFormatter $dates): string
    {
        $listed = $preview->problem === '' ? ServerShowsWrongRow::listOf($preview) : [];
        $files = ServerShowsWrongRow::shownWrongFiles($listed);

        return $row === null || $files === '' ? '' : ServerShowsRightSentence::of($row, $connection, $dates, $files, ServerShowsWrongRow::namesAFileByItsAirDate($listed), fn(EpisodeOrderLine $used, EpisodeOrderLine $shown): bool => $this->review->numberedAlike($row->titleId, $used, $shown));
    }

    /**
     * The order the server shows the series in, as `service|value` of the row of the season table
     * its icon stands on, which Choose Episodes opens on, so it lists the order this dialog lists
     * the files in. '' where the order has no row in the table, and Choose Episodes then waits for
     * the person to choose an order in its box.
     */
    private static function shownOrder(?EpisodeOrderReviewRow $row, string $connection): string
    {
        if ($row === null || $connection === '') {
            return '';
        }
        $user = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->connectionKey === $connection && $user->line !== null);
        $line = $user === null || $user->line === null ? null : ($row->lines[$user->line] ?? null);

        return $line === null ? '' : $line->service . '|' . $line->value;
    }

    /**
     * GET /partials/title/{id}/server-shows-wrong?connection=, the dialog of the files a media
     * server shows wrong, such as Files Jellyfin Shows Wrong: each file the media server shows as
     * the wrong episode, as no episode, or as an episode Tabularr cannot tell, in the order it
     * shows the series in now, with the episode title its file name gives, Sonarr's, and the
     * server's, and under All Files every other file too. Under the list a sentence for each kind
     * of file says what is wrong and ends in a button that opens the dialog where a person puts it
     * right, Rename in Sonarr or Choose Episodes, and a sentence says what puts the files right
     * where Tabularr knows. It reads this one series on this one server when a person opens it,
     * and it changes nothing and sets no order, because Set Episode Order only changes an order,
     * and its buttons only open another dialog. The server's cell in a card's season table and the
     * server's line in the card's warning open it.
     */
    public function serverShowsWrong(Request $request): Response
    {
        $titleId = $request->getRouteId() ?? 0;
        $key = $request->getStringQuery('connection');
        $connection = $this->preview->connection($key);
        // A server still applying the order Set Episode Order set is moving its files, so the dialog is not read and says so, as the card's cell does.
        $applying = $connection === null ? '' : $this->preview->applyingAt($connection, $titleId);
        if ($connection !== null && $applying !== '') {
            return Response::html($this->viewRenderer->render('partials/server-shows-wrong-modal.php', [
                'preview'    => new OrderPreview($titleId, '', [], null, '', null),
                'serverName' => $connection->name,
                'typeLabel'  => OrderServer::labelOf($connection),
                'art'        => $this->titleArt->forTitle($titleId, facts: [$connection->name]),
                'rightText'  => '',
                'shownOrder' => '',
                'applying'   => $connection->name . ' ' . EpisodeServerShows::applyingText($applying) . '.',
            ]));
        }
        $read = $connection === null
            ? Result::invalidArgumentFailure('That series is no longer on the media server.')->withCategory(LogCategory::forClass(self::class))
            // A kept read is of the moment it was made, and this dialog says what the server shows now, so it always asks the server.
            : $this->preview->read($connection, $titleId, OrderWish::of(OrderWishKind::Now->value), fresh: true)->log($this->resultHandler, __METHOD__);
        $preview = $read->isSuccess() ? $read->getValue() : new OrderPreview($titleId, '', [], null, ReaderMessage::of($read), null);
        $type = $connection === null ? 'the media server' : OrderServer::labelOf($connection);
        $row = $preview->problem === '' ? $this->reviewRow($titleId) : null;
        $right = $this->rightSentence($preview, $row, $key, $this->dates->forBrowser((string) $request->getHeader('Accept-Language', '')));

        $response = Response::html($this->viewRenderer->render('partials/server-shows-wrong-modal.php', [
            'preview'    => $preview,
            'serverName' => $connection->name ?? '',
            'typeLabel'  => $type,
            'art'        => $connection === null ? null : $this->titleArt->forTitle($titleId, facts: [$connection->name]),
            'rightText'  => $right,
            'shownOrder' => self::shownOrder($row, $key),
            'readAgain'  => $connection === null || $preview->problem !== '' ? '' : ($this->preview->keptShows($connection, $titleId)?->renamedReadSentence() ?? ''),
        ]));

        // The dialog kept its read, so the card's cell of this series and server asks for its count and shows the same read.
        return $read->isSuccess() && $preview->problem === ''
            ? $response->withHeader('HX-Trigger', EpisodeServerShows::readEvent($titleId, $key))
            : $response;
    }

    /**
     * GET /partials/title/{id}/set-episode-order/shows-now, the cell of a media server in a season
     * table, on the row of the order it shows the series in, for a server whose newest read of the
     * series is the one the Set dialog kept: how many files it shows as the wrong episode, how many
     * are missing, and how many Tabularr cannot tell, or All correct, counted from that read. Where
     * no read is kept, or it holds no episode of the series, the answer is empty with code 204, so
     * the cell keeps what it shows. A card is a preview, which asks a server nothing, so a connection
     * without an address or a key still counts, as a sync's count does, and only one that is turned
     * off counts nothing. With `opens=1` a count opens the dialog of the files that server shows wrong, as a card's does.
     */
    public function showsNow(Request $request): Response
    {
        $titleId = $request->getRouteId() ?? 0;
        $connection = $this->preview->keptConnection($request->getStringQuery('connection'));
        $shows = $connection === null ? null : $this->preview->keptShows($connection, $titleId);
        if ($connection === null || $shows === null) {
            return Response::html('', 204);
        }

        return Response::html($this->viewRenderer->render('partials/review-matches-server-cell.php', [
            'serverShows'   => EpisodeOrderReviewRow::shownCell($shows, $connection->id, $shows->typeLabel),
            'serverOpens'   => $request->getStringQuery('opens') === '1',
            'seasonTitleId' => $titleId,
        ]));
    }

    /**
     * GET /partials/title/{id}/set-episode-order/would-show, the sentence of the Set panel of an
     * Episode Matching card, counted from the server's own list of the order the card is open on.
     * A card is a preview, which asks a server nothing, so it counts only from the read the Set
     * dialog kept, and says plainly when none is kept, because the dialog reads the list when a
     * person opens it. A connection Tabularr cannot use, because it is turned off, has no address
     * or key, or is no longer in Tabularr, answers nothing, so the panel keeps what the last read
     * found and says nothing it cannot count.
     */
    public function wouldShow(Request $request): Response
    {
        $titleId = $request->getRouteId() ?? 0;
        $connection = $this->preview->connection($request->getStringQuery('connection'));
        $asked = $request->getStringQuery('server');
        if ($connection === null) {
            return Response::html('');
        }
        $type = OrderServer::labelOf($connection);
        $server = $asked !== '' ? $asked : $type;
        $wish = $request->getStringQuery('wish');
        $read = $this->preview->readMany($connection, [$titleId => OrderWish::of($wish)], keptOnly: true)->log($this->resultHandler, __METHOD__);
        $one = $read->isSuccess() ? $read->getValue()[$titleId] ?? null : null;
        $failed = $read->isFailure() ? ReaderMessage::of($read) : ($one !== null && $one->isFailure() ? ReaderMessage::of($one) : '');
        $sentence = match (true) {
            $failed !== '' => OrderPrediction::sentences(new OrderPreview($titleId, '', [], null, $failed, null), $server),
            $one === null  => OrderPrediction::notKept($server),
            default        => OrderPrediction::sentences($one->getValue(), $server),
        };

        return Response::html($this->viewRenderer->render('partials/review-matches-would-show.php', [
            'sentence'   => $sentence,
            'titleId'    => $titleId,
            'connection' => $request->getStringQuery('connection'),
            'wish'       => $wish,
            'server'     => $asked,
        ]));
    }

    /**
     * GET /partials/set-episode-order/rows, several series of the dialog's shown page, each as a
     * table part the dialog puts in place of the one it has. `series` lists each as `id=wish`. With
     * `kept=1` only the series with a kept read come back, and Plex is asked nothing about the
     * others, so the page shows what was kept at once. Without it each series is read, from its kept
     * read or from Plex, and the series share one reading of the accounts.
     */
    public function rows(Request $request): Response
    {
        $connection = $this->preview->connection($request->getStringQuery('connection'));
        $wishes = [];
        foreach (explode(',', $request->getStringQuery('series')) as $pair) {
            [$id, $wish] = [...explode('=', $pair, 2), ''];
            $titleId = Cast::toPositiveIntOrNull($id);
            if ($titleId !== null && count($wishes) < SettingsRegistry::SET_EPISODE_ORDER_PAGE_SIZE) {
                $wishes[$titleId] = OrderWish::of($wish);
            }
        }
        $read = $connection === null || $wishes === [] ? null : $this->preview->readMany($connection, $wishes, $request->getBoolQuery('kept'))->log($this->resultHandler, __METHOD__);
        if ($read === null || $read->isFailure()) {
            return Response::html('');
        }
        $mode = $request->getStringQuery('mode');
        $dates = $this->dates->forBrowser((string) $request->getHeader('Accept-Language', ''));
        $html = '';
        foreach ($read->getValue() as $titleId => $one) {
            $wish = $wishes[$titleId]?->toString() ?? '';
            $html .= '<tbody data-set-order-series="' . $titleId . '" data-set-order-wish="' . ViewEscape::escape($wish) . '">'
                . $this->viewRenderer->render('partials/set-episode-order/row.php', [
                    'preview'       => $one->isSuccess() ? $one->getValue() : new OrderPreview($titleId, '', [], null, ReaderMessage::of($one), null),
                    'mode'          => $mode,
                    'connection'    => $connection->id,
                    'allowed'       => $connection->allows(ConnectionChange::EpisodeOrders),
                    'dateFormatter' => $dates,
                    'now'           => time(),
                ])
                . '</tbody>';
        }

        return Response::html($html);
    }

    /** GET /partials/set-episode-order/pager, the shared pager for a page of the series a filter shows. */
    public function pager(Request $request): Response
    {
        return Response::html($this->viewRenderer->render('partials/set-episode-order/pager.php', [
            'page'     => max(1, $request->getIntQuery('page', 1)),
            'total'    => max(0, $request->getIntQuery('total', 0)),
            'pageSize' => SettingsRegistry::SET_EPISODE_ORDER_PAGE_SIZE,
        ]));
    }

    /**
     * POST /ui/set-episode-order/check, whether the kept reads of the shown page still hold. Each
     * one that does not is forgotten, and the answer names those series so the dialog reads them
     * from Plex again.
     */
    public function check(Request $request): Response
    {
        $connection = $this->preview->connection($request->getStringInput('connection'));
        if ($connection === null) {
            $this->logger->notice(NameMark::fromStars('The series of *Set Episode Order* were not checked: the connection is gone.'), LogCategory::forClass(self::class));

            return ApiResponder::error('That media server is no longer connected.', 422, 'invalid_argument');
        }
        $checked = $this->preview->check($connection, self::titles($request))->log($this->resultHandler, __METHOD__);

        return $checked->isFailure()
            ? ApiResponder::error('Tabularr could not ask ' . $connection->name . ' whether the series changed, so the dialog shows what it read before.', 502, 'dependency')
            : ApiResponder::ok(['forgotten' => $checked->getValue()]);
    }

    /** POST /ui/set-episode-order/forget, Read Again from Plex for the series named. */
    public function forget(Request $request): Response
    {
        $connection = $this->preview->connection($request->getStringInput('connection'));
        $forgotten = $connection === null ? null : $this->preview->forget($connection, self::titles($request))->log($this->resultHandler, __METHOD__);

        return $forgotten === null || $forgotten->isFailure()
            ? ApiResponder::error('Tabularr could not forget what it read of the series.', 500, 'database')
            : ApiResponder::ok(['forgotten' => $forgotten->getValue()]);
    }

    /**
     * POST /ui/set-episode-order/new-orders, Look for New Orders for the series named in `titles`:
     * it starts the task that fetches each series' orders from TMDB and TVDB again and asks Plex to
     * refresh it, and answers the job's id, whose progress the dialog shows over Mercure. Both ask only
     * when a person presses the button, and the dialog reads the series from Plex again when the
     * job ends.
     */
    public function newOrders(Request $request): Response
    {
        $connection = $this->preview->connection($request->getStringInput('connection'));
        $titleIds = self::titles($request);
        if ($titleIds === [] || $connection === null) {
            $this->logger->notice(NameMark::fromStars('*Set Episode Order* did not look for new orders: the series or the connection is gone.'), LogCategory::forClass(self::class));

            return ApiResponder::error('That series is no longer on the media server.', 422, 'invalid_argument');
        }
        $rowId = $this->preview->rowId($connection)->log($this->resultHandler, __METHOD__);
        $launched = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(LookForNewOrdersSystemTask::class),
            'trigger_source' => 'manual',
            'options'        => [
                LookForNewOrdersSystemTask::OPTION_CONNECTION => $rowId->isSuccess() ? [$rowId->getValue()] : [],
                LookForNewOrdersSystemTask::OPTION_SERIES     => $titleIds,
            ],
        ])->log($this->resultHandler, __METHOD__);
        if ($launched->isFailure()) {
            $this->logger->notice(NameMark::fromStars('*Look for New Orders* was not started: ') . $launched->getMessage(), LogCategory::forClass(self::class));

            return ApiResponder::error(ReaderMessage::of($launched), 422, 'invalid_argument');
        }
        $payload = $launched->getValue();

        return ApiResponder::ok(['job_id' => is_array($payload) ? Cast::toInt($payload['job_id'] ?? 0) : 0]);
    }

    /** @return list<int> the series a request names in `titles` */
    private static function titles(Request $request): array
    {
        $titles = $request->getBodyParam('titles');

        return Cast::toUniquePositiveIntList(is_array($titles) ? $titles : explode(',', Cast::toString($titles)));
    }

    /**
     * POST /ui/title/{id}/set-episode-order/refresh asks the media server to fetch the series'
     * metadata again. The dialog's button and the Plex panel of an Episode Matching card both ask
     * it, and `from=card` says the answer stands on the card, where no dialog shows the orders, so
     * it names the next sync, which reads them.
     */
    public function refresh(Request $request): Response
    {
        $titleId = $request->getRouteId();
        $connection = $this->preview->connection($request->getStringInput('connection'));
        $refused = match (true) {
            $titleId === null || $connection === null => 'That series is no longer on the media server.',
            !$connection->allows(ConnectionChange::EpisodeOrders) => ConnectionChange::EpisodeOrders->isOffIn($connection),
            default => '',
        };
        if ($refused !== '' || $titleId === null || $connection === null) {
            $this->logger->notice('A series was not refreshed on its media server: ' . $refused, LogCategory::forClass(self::class));

            return Response::html(self::errorLine($refused));
        }
        $asked = $this->preview->refresh($connection, $titleId)->log($this->resultHandler, __METHOD__);

        return Response::html($asked->isFailure()
            ? self::errorLine(ReaderMessage::of($asked))
            : EmptyState::line(
                OrderServer::labelOf($connection) . ($request->getStringInput('from') === 'card'
                    ? ' refreshes the series, and the next sync of it reads the orders it lists.'
                    : ' refreshes the series. Open this dialog again in a minute for its orders.'),
                Icon::StatusInfo,
                attributes: ['role' => 'status'],
            ));
    }

    /** GET /ui/title/{id}/set-episode-order.csv, the episodes of one series before and after. */
    public function export(Request $request): Response
    {
        $read = $this->read($request)->log($this->resultHandler, __METHOD__);
        $plan = $read->isSuccess() ? $read->getValue()->plan : null;
        $stream = fopen('php://temp', 'w+');
        if ($plan === null || $stream === false) {
            return Response::html(self::errorLine('The episodes could not be read.'), 404);
        }
        $preview = $read->getValue();
        $csv = new CsvWriter($stream);
        $csv->writeRow(['Series', 'Library', 'File', 'File Holds', $preview->server . ' Shows Now', $preview->server . ' Will Show', 'Result']);
        foreach ($plan->shows as $show) {
            foreach ($plan->of($show) as $episode) {
                $csv->writeRow([
                    $preview->name,
                    $show->libraryName,
                    $episode->now->fileCode(),
                    $episode->held->name ?? '',
                    $episode->now->shownName(),
                    $episode->then?->shownName() ?? 'Not matched',
                    OrderPreview::resultText($episode->result),
                ]);
            }
        }
        if ($csv->finish()->isFailure()) {
            fclose($stream);

            return Response::html(self::errorLine('The CSV file could not be written.'), 500);
        }
        rewind($stream);
        $body = (string) stream_get_contents($stream);
        fclose($stream);

        // Named after the series and the order it shows, so two series exported one after the
        // other save under names of their own.
        $show = $plan->show();

        return new Response($body, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => ContentDisposition::attachment(ContentDisposition::fileName($show->label() . ' - ' . $show->orderText($plan->orderId), 'csv', 'episode-order-' . $preview->titleId)),
            'Cache-Control'       => 'no-store',
        ]);
    }

    /** POST /ui/set-episode-order starts Set Episode Order in Media Servers, or its dry run. */
    public function start(Request $request): Response
    {
        $connection = $this->preview->connection($request->getStringInput('connection'));
        $launched = $this->launch(
            $connection,
            Cast::toNonEmptyStringList($request->getBodyParam('series')),
            $request->getBoolInput('save_first'),
            $request->getBoolInput('put_back'),
            Cast::toUniquePositiveIntList($request->getBodyParam('preserve')),
            $request->getBoolInput('dry_run'),
        );
        if ($launched->isFailure()) {
            $this->logger->notice(NameMark::fromStars('*Set Episode Order in Media Servers* was not started: ') . $launched->getMessage(), LogCategory::forClass(self::class));

            return ApiResponder::error(ReaderMessage::of($launched), 422, 'invalid_argument');
        }
        $payload = $launched->getValue();

        return ApiResponder::ok(['job_id' => is_array($payload) ? Cast::toInt($payload['job_id'] ?? 0) : 0]);
    }

    /**
     * Queues Set Episode Order in Media Servers for the series named as `id=wish`.
     *
     * @param list<string> $series
     * @param list<int> $preserve
     * @return Result<mixed>
     */
    private function launch(?Connection $connection, array $series, bool $save, bool $putBack, array $preserve, bool $dryRun): Result
    {
        $rowId = $connection === null ? null : $this->preview->rowId($connection)->log($this->resultHandler, __METHOD__);

        return $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(SetEpisodeOrderSystemTask::class),
            'trigger_source' => 'manual',
            'options'        => [
                SetEpisodeOrderSystemTask::OPTION_CONNECTION => $rowId !== null && $rowId->isSuccess() ? [$rowId->getValue()] : [],
                SetEpisodeOrderSystemTask::OPTION_SERIES     => $series,
                SetEpisodeOrderSystemTask::OPTION_SAVE       => $save,
                SetEpisodeOrderSystemTask::OPTION_PUT_BACK   => $putBack,
                SetEpisodeOrderSystemTask::OPTION_PRESERVE   => $preserve,
                SetEpisodeOrderSystemTask::OPTION_DRY_RUN    => $dryRun,
            ],
        ])->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<OrderPreview> */
    private function read(Request $request): Result
    {
        $titleId = $request->getRouteId();
        $connection = $this->preview->connection($request->getStringQuery('connection'));
        if ($titleId === null || $connection === null) {
            return Result::invalidArgumentFailure('That series is no longer on the media server.')->withCategory(LogCategory::forClass(self::class));
        }

        return $this->preview->read($connection, $titleId, OrderWish::of($request->getStringQuery('wish')));
    }

    /**
     * @param list<int> $titleIds
     * @return list<OrderTarget>
     */
    private function targets(Connection $connection, array $titleIds): array
    {
        $targets = $this->preview->targets($connection, $titleIds)->log($this->resultHandler, __METHOD__);

        return $targets->isSuccess() ? $targets->getValue() : [];
    }

    /** @return list<array{value: string, label: string}> what the dialog for several series can ask of each */
    public static function wishes(): array
    {
        return array_map(static fn(string $wish): array => ['value' => $wish, 'label' => match ($wish) {
            'best'             => 'Closest Order of Each Series',
            'order:tmdbAiring' => 'The Movie Database',
            'pin'              => 'TVDB as Now',
            default            => 'Library Default',
        }], self::WISHES);
    }

    private static function errorLine(string $message): string
    {
        return EmptyState::line($message, Icon::ErrorAlert, error: true, attributes: ['role' => 'alert']);
    }
}
