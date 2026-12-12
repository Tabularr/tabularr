<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Database\TitleSearch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\TitlePage;
use App\Core\Utils\Cast;
use App\Core\Utils\CsvWriter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\ShownEpisodeSeries;
use App\Web\Config\Icon;
use App\Web\Http\ApiResponder;
use App\Web\Http\ContentDisposition;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderPanel;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesViewName;
use App\Web\Services\EpisodeOrderChoices;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\EpisodeRenameOnCard;
use App\Web\Services\NextEpisodeWarning;
use App\Web\Services\ProviderMatchesNotifier;
use App\Web\Services\SetEpisodeOrderPreview;
use App\Web\Services\TitleModalArt;
use App\Web\Services\WrongEpisodeReview;
use App\Web\Templating\ViewRenderer;

/**
 * A series' episode orders on its Order tab, the side by side list, the actions of Metadata
 * Matches' Episode Matching and Media Server Matching areas, and their CSV files. None of these
 * routes is public. The Order tab only shows the orders, so every action answers the place on
 * Metadata Matches or in Compare Episodes it was taken from.
 */
final class EpisodeOrderController
{
    public function __construct(
        private readonly EpisodeOrderReview $orders,
        private readonly NextEpisodeWarning $nextEpisode,
        private readonly EpisodeOrderChoices $choices,
        private readonly WrongEpisodeReview $wrong,
        private readonly ViewRenderer $viewRenderer,
        private readonly ResultHandler $resultHandler,
        private readonly TitleModalArt $titleArt,
        private readonly LoggerInterface $logger,
        private readonly DateFormatterFactory $dates,
        private readonly ProviderMatchesNotifier $matchesChanged,
        private readonly SetEpisodeOrderPreview $keptReads,
        private readonly EpisodeRenameOnCard $renameOnCard,
    ) {}

    /**
     * GET /partials/title/{id}/episode-orders, the Order tab: the series' season table as its card
     * on Episode Matching draws it, with the warnings of what media servers show wrong.
     */
    public function tab(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }

        return $this->tabResponse($request, $titleId);
    }

    /**
     * GET /ui/episode-orders/listed?titles=1,2, the sentences that say under which views of Episode
     * Matching and which half of Media Server: No Match the series a finished Set Episode Order in
     * Media Servers set are listed now.
     */
    public function listed(Request $request): Response
    {
        $titleIds = array_values(array_unique(array_filter(array_map(intval(...), explode(',', $request->getStringQuery('titles'))), static fn(int $id): bool => $id > 0)));
        if ($titleIds === []) {
            $this->logger->notice('listed: no series was named', LogCategory::forClass(self::class));

            return ApiResponder::error('No series was named.', 400, 'invalid_argument');
        }
        $listed = $this->orders->listedNow($titleIds)->log($this->resultHandler, __METHOD__);

        return $listed->isFailure()
            ? ApiResponder::error(ReaderMessage::of($listed), 500, 'db_error')
            : ApiResponder::ok(['sentence' => $listed->getValue()]);
    }

    /** GET /partials/title/{id}/episode-compare, the side by side list in a dialog. */
    public function compare(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }

        // The dialog's own list names the provider and the order in one value.
        [$service, $order] = [...explode('|', $request->getStringQuery('pick'), 2), ''];
        if ($service === '') {
            [$service, $order] = [$request->getStringQuery('service'), $request->getStringQuery('order')];
        }

        return $this->compareResponse($request, $titleId, $service, $order, $request->getBoolQuery('body'));
    }

    /**
     * POST /ui/title/{id}/episode-match, what a person says a file holds. Each of the file's lists
     * sends one `provider_ids[]`: the first `auto`, `none`, or an episode, and each further list an
     * episode the file holds too, or nothing.
     */
    public function answer(Request $request): Response
    {
        $titleId = $request->getRouteId();
        $entryId = (int) $request->getStringInput('entry_id');
        $service = $request->getStringInput('service');
        if ($titleId === null || $entryId < 1) {
            return Response::html(self::errorLine('Invalid episode.'), 400);
        }
        $choice = Cast::toUniqueTrimmedNonEmptyStringList($request->getInputParam('provider_ids'));
        $done = $this->orders->answer($titleId, $entryId, $service, $choice)->log($this->resultHandler, __METHOD__);
        if ($done->isFailure()) {
            return Response::html(self::errorLine(ReaderMessage::of($done)), $done->isInvalidArgumentFailure() ? 400 : 500);
        }

        return $this->compareResponse($request, $titleId, $service, $request->getStringInput('order'), true);
    }

    /** POST /ui/title/{id}/episode-match/clear, taking back every answer for a provider. */
    public function clearAnswers(Request $request): Response
    {
        $titleId = $request->getRouteId();
        $service = $request->getStringInput('service');
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }
        $done = $this->orders->clearAnswers($titleId, $service)->log($this->resultHandler, __METHOD__);
        if ($done->isFailure()) {
            return Response::html(self::errorLine(ReaderMessage::of($done)), 500);
        }

        return $this->compareResponse($request, $titleId, $service, $request->getStringInput('order'), true);
    }

    /**
     * POST /ui/title/{id}/episode-orders/use, the app following an order. On Metadata Matches the
     * card draws itself again with what Use did and its Undo, so Set in Plex stays in reach, and in
     * Compare Episodes the footer does.
     */
    public function useOrder(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }

        return $request->getStringInput('from') === 'compare' ? $this->useInCompare($request, $titleId) : $this->useOnCard($request, $titleId);
    }

    /**
     * POST /ui/title/{id}/episode-orders/undo-use, which takes back a Set in Tabularr on Metadata
     * Matches: it chooses again the order chosen before and saves again the first source Set in
     * Tabularr moved, and the card draws itself again with the Set in Tabularr button back where the
     * Undo stood. Undo on a row of the Episode: Set by You view sends `refill`, and its page is drawn
     * again in place instead.
     */
    public function undoUse(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }
        // An empty first source is the default that Use moved, which the Undo puts back, and only
        // a first source left out means that Use moved none.
        $firstSource = $request->getStringInputIfSent('first_source');
        $done = $this->choices->undoUse($titleId, $request->getStringInput('service'), $request->getStringInput('order'), $firstSource)
            ->log($this->resultHandler, __METHOD__);
        if ($request->getStringInput('from') === 'compare') {
            $response = $this->compareFooter($request, $titleId, $request->getStringInput('compare_service'), $request->getStringInput('compare_order'), $done->isSuccess() ? $done->getValue() : ReaderMessage::of($done), $done->isFailure(), null);

            return $done->isFailure() ? $response : MetadataChoicesController::announceOrder($response, $titleId, $this->logger);
        }
        // Undo on a row of Set in Tabularr draws the page again in place, so the row leaves and the later rows move up.
        if ($request->getStringInput('refill') === '1' && $done->isSuccess()) {
            return MetadataChoicesController::announceOrder($this->matchesChanged->refill(Response::html(''), [$titleId]), $titleId, $this->logger);
        }
        $response = $this->card($titleId, $request->getStringInput('card_order'), $done->isSuccess() ? $done->getValue() : ReaderMessage::of($done), $done->isFailure(), null, self::pressedAt($request), $request->getStringInput('used_service'), $request->getStringInput('used'), $request->getStringInput('view_group'));

        return $done->isFailure() ? $response : MetadataChoicesController::announceOrder($response, $titleId, $this->logger);
    }

    /**
     * Set in Tabularr in the footer of Compare Episodes. It reads the order chosen before, so the
     * Undo that takes the button's place can choose it again, and draws the footer again.
     */
    private function useInCompare(Request $request, int $titleId): Response
    {
        $service = $request->getStringInput('service');
        $order = $request->getStringInput('order');
        $before = $this->choices->chosenValue($titleId)->log($this->resultHandler, __METHOD__);
        $chosen = $this->choices->choose($titleId, $service, $order)->log($this->resultHandler, __METHOD__);
        $used = self::used($chosen);
        $moved = $chosen->isSuccess() ? $chosen->getValue()->undo : null;
        $undo = $chosen->isSuccess() && $before->isSuccess()
            ? array_filter(['service' => $service, 'order' => $before->getValue(), 'first_source' => $moved], static fn(?string $value): bool => $value !== null)
            : null;
        $response = $this->compareFooter($request, $titleId, $service, $order, $used->isSuccess() ? $used->getValue() : ReaderMessage::of($used), $used->isFailure(), $undo);

        return $undo === null ? $response : MetadataChoicesController::announceOrder($response, $titleId, $this->logger);
    }

    /**
     * Use from a card of Metadata Matches. It reads the order chosen before, so the card's Undo
     * can choose it again, then draws the card again with the Undo where the pressed Use stood.
     * The Undo carries where that was and which order Use chose, so after the Undo the card
     * draws the Use button back in its place and says what the Undo did beside it.
     */
    private function useOnCard(Request $request, int $titleId): Response
    {
        $service = $request->getStringInput('service');
        $order = $request->getStringInput('order');
        $at = self::pressedAt($request);
        $before = $this->choices->chosenValue($titleId)->log($this->resultHandler, __METHOD__);
        $chosen = $this->choices->choose($titleId, $service, $order)->log($this->resultHandler, __METHOD__);
        $used = self::used($chosen);
        $moved = $chosen->isSuccess() ? $chosen->getValue()->undo : null;
        // The order is saved even where its episodes wait, so Undo is offered whenever it is.
        $undo = $chosen->isSuccess() && $before->isSuccess()
            ? array_filter(['service' => $service, 'order' => $before->getValue(), 'first_source' => $moved, 'at' => $at, 'used_service' => $service, 'used' => $order], static fn(?string $value): bool => $value !== null)
            : null;
        $response = $this->card($titleId, $request->getStringInput('card_order'), $used->isSuccess() ? $used->getValue() : ReaderMessage::of($used), $used->isFailure(), $undo, $at, $service, $order, $request->getStringInput('view_group'));

        return $moved === null ? $response : MetadataChoicesController::announceOrder($response, $titleId, $this->logger);
    }

    /**
     * Where on a card of Metadata Matches a person pressed Set in Tabularr: `panel` for the button in
     * the Tabularr panel, or '' for anywhere else, such as Compare Episodes.
     */
    private static function pressedAt(Request $request): string
    {
        return $request->getStringInput('at') === 'panel' ? 'panel' : '';
    }

    /**
     * GET /partials/title/{id}/episode-order-card, one card of Metadata Matches' Episode Matching
     * area drawn in its own place: open on the order `card_order` names, as `service|value`, which a
     * click on an order's name sends, or closed when it names none. A card that waits for a fetch or
     * a change in Plex is drawn again this way when a task ends, so it stays where it is whatever
     * view the series now belongs to. It tells no other page anything, because it changes nothing.
     */
    public function cardView(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }
        $row = $this->orders->rowFor($titleId)->log($this->resultHandler, __METHOD__);
        if ($row->isFailure() || $row->getValue() === null) {
            return Response::html(self::errorLine('The episode orders of this series could not be read.'), $row->isFailure() ? 500 : 404);
        }

        $viewGroup = $request->getStringQuery('view_group');

        $cardOrder = $request->getStringQuery('card_order');

        return Response::html($this->viewRenderer->render('partials/review-matches-order-card.php', [
            'row' => $this->renameOnCard->forCard($this->keptReads->withKeptReads($row->getValue()), $cardOrder),
            'cardOrder' => $cardOrder,
            'viewGroup' => $viewGroup,
            'serverNow' => $this->serverHalfNow($titleId, $viewGroup),
        ]));
    }

    /**
     * A card of Metadata Matches' Episode Matching area drawn again in its own place, open on the
     * order it was open on, with what an action did in a toast beside the button that now stands
     * where the pressed one did, or the line alone where the series no longer has a card.
     *
     * @param string $cardOrder The order the card is open on, as `service|value`, or '' for a closed card.
     * @param array<string, string>|null $undo What the Undo posts, or null for no Undo.
     * @param string $at Where the person pressed the button, as {@see pressedAt()} reads it.
     * @param string $usedService The provider type of the order Set in Tabularr chose.
     * @param string $usedOrder The order Set in Tabularr chose.
     * @param string $viewGroup The group of the view the card stands in, which a card in another group says it moved from.
     */
    private function card(int $titleId, string $cardOrder, string $notice, bool $failed, ?array $undo, string $at = '', string $usedService = '', string $usedOrder = '', string $viewGroup = ''): Response
    {
        $row = $this->orders->rowFor($titleId)->log($this->resultHandler, __METHOD__);
        if ($row->isFailure() || $row->getValue() === null) {
            return $this->matchesChanged->answer(Response::html($this->viewRenderer->render('partials/review-matches-done.php', [
                'notice' => $notice,
                'failed' => $failed,
                'titleId' => $titleId,
                'undo' => null,
            ])));
        }

        return $this->matchesChanged->answer(Response::html($this->viewRenderer->render('partials/review-matches-order-card.php', [
            'row' => $this->renameOnCard->forCard($this->keptReads->withKeptReads($row->getValue()), $cardOrder),
            'cardOrder' => $cardOrder,
            'viewGroup' => $viewGroup,
            'serverNow' => $this->serverHalfNow($titleId, $viewGroup),
            'done' => ['notice' => $notice, 'failed' => $failed, 'undo' => $undo, 'at' => $at, 'usedService' => $usedService, 'used' => $usedOrder],
        ])));
    }

    /**
     * The half of Media Server: No Match that lists the series now, `switch` or `needs`, or '' when
     * neither half lists it, for a card drawn for a half of that page, so the card says where its
     * series now belongs. It is null for a card of any other view and when the halves cannot be read,
     * and then the card says nothing of a move. The halves are the ones the page lists from, which
     * {@see EpisodeOrderReview::serverGroups()} keeps until a table they are read from changes.
     */
    private function serverHalfNow(int $titleId, string $viewGroup): ?string
    {
        return str_starts_with($viewGroup, 'server-') ? $this->serverHalfOf($titleId) : null;
    }

    /**
     * The half of Media Server: No Match that lists the series, `switch` or `needs`, or '' when
     * neither half lists it, or null when the halves cannot be read.
     */
    private function serverHalfOf(int $titleId): ?string
    {
        $halves = $this->orders->serverGroups($this->wrong->kinds())->log($this->resultHandler, __METHOD__);

        return $halves->isSuccess() ? $halves->getValue()[$titleId] ?? '' : null;
    }

    /**
     * POST /ui/title/{id}/episode-orders/fetch, the orders of TMDB and TVDB of a series no pass
     * asked for, from its card on Episode Matching, which draws itself again with the orders fetched.
     */
    public function fetchOrders(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }
        $done = $this->orders->fetchOrders($titleId)->log($this->resultHandler, __METHOD__);

        return $this->card($titleId, $request->getStringInput('card_order'), $done->isFailure() ? ReaderMessage::of($done) : 'Tabularr fetched the other orders of this series from ' . ListWords::joined($done->getValue()) . '.', $done->isFailure(), null, viewGroup: $request->getStringInput('view_group'));
    }

    /**
     * POST /ui/title/{id}/episode-orders/hide. From a card of Episode Matching, sent with `from`
     * review, the card is drawn again in its own place in its new state, saying where the series
     * now belongs, and leaves the view only when the page is loaded again.
     */
    public function hide(Request $request): Response
    {
        return $this->act($request, fn(int $titleId): Result => $this->orders->setHidden($titleId, true));
    }

    /** POST /ui/title/{id}/episode-orders/unhide, drawn as {@see hide()} is. */
    public function unhide(Request $request): Response
    {
        return $this->act($request, fn(int $titleId): Result => $this->orders->setHidden($titleId, false));
    }

    /** POST /ui/wrong-episodes/{id}/unhide, listing one hidden file under Media Server Matching again. */
    public function unhideFile(Request $request): Response
    {
        $rowId = $request->getRouteId();
        if ($rowId === null) {
            return Response::html(self::errorLine('Invalid file.'), 400);
        }
        $done = $this->wrong->unhide($rowId)->log($this->resultHandler, __METHOD__);

        return $done->isFailure()
            ? Response::html('<tr><td colspan="4">' . self::errorLine(ReaderMessage::of($done)) . '</td></tr>', 500)
            : $this->matchesChanged->refill(Response::html(''));
    }

    /**
     * POST /ui/title/{id}/wrong-episodes/hide, Hide on a series' card under Media Server: No Match,
     * hiding every file of the series a media server shows wrong, of every kind that is on, while it
     * shows them so. Hidden then lists the files with Unhide. It answers with nothing, after which
     * the page draws itself again in place, so the later cards move up into the series' place.
     */
    public function hideTitle(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }
        $done = $this->wrong->hide($titleId)->log($this->resultHandler, __METHOD__);

        return $done->isFailure()
            ? Response::html(self::errorLine(ReaderMessage::of($done)), 500)
            : $this->matchesChanged->refill(Response::html(''));
    }

    /**
     * POST /ui/title/{id}/next-episode/hide, hiding the next episode's warning for a series from its
     * card on Episode Matching, which draws itself again without the warning.
     */
    public function hideNextEpisode(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }
        $done = $this->nextEpisode->hide($titleId)->log($this->resultHandler, __METHOD__);

        return $this->card($titleId, $request->getStringInput('card_order'), $done->isFailure() ? ReaderMessage::of($done) : 'The warning of the next episode is hidden for this series.', $done->isFailure(), null, viewGroup: $request->getStringInput('view_group'));
    }

    /** GET /ui/metadata-matches/episode-orders.csv, one group as a CSV file, narrowed by the page's search. */
    public function exportGroup(Request $request): Response
    {
        $group = EpisodeOrderGroup::tryFrom($request->getStringQuery('group')) ?? EpisodeOrderGroup::Needs;
        if ($group->listsWhatWasSet()) {
            return Response::html(self::errorLine('This group has no CSV file.'), 404);
        }
        $read = $this->orders->page($group, -1, 0, TitleSearch::of($request->getStringQuery('q')))->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Response::html(self::errorLine('The group could not be read.'), 500);
        }
        $rows = [['Group', 'Series', 'Year', 'Folder', 'Status', 'Media Server Order', 'Closest Order', 'Plex Offers It', 'Episodes', 'Same Episode Number', 'Different Episode Number', 'Needs Review', 'Not in This Order', 'Newest Episode at the Same Episode Number']];
        foreach ($read->getValue() as $row) {
            $best = $row->best();
            $score = $best?->score;
            $newest = $row->newestFits === null ? '' : ($row->newestFits ? 'Yes' : 'No');
            $rows[] = [$group->label(), $row->title, $row->year, $row->folder, $row->status, $row->serverOrder, $best?->name() ?? '', $best->offered ?? '', $best?->total(), $score?->same, $score?->other, $score?->review, $score?->missing, $newest];
        }

        return self::csv($rows, self::csvName(MatchesViewName::group($group)));
    }

    /** GET /ui/title/{id}/episode-compare.csv, the side by side list as a CSV file. */
    public function exportCompare(Request $request): Response
    {
        $titleId = $request->getRouteId();
        $read = $titleId === null ? null : $this->orders->compare($titleId, $request->getStringQuery('service'), $request->getStringQuery('order'))->log($this->resultHandler, __METHOD__);
        if ($read === null || $read->isFailure()) {
            return Response::html(self::errorLine('The episodes could not be read.'), 404);
        }
        $compared = $read->getValue();
        $rows = [['Series', 'File', "File's Name", 'Aired', $compared['provider'] . ' Number', $compared['provider'] . ' Name', $compared['provider'] . ' Aired', 'State', 'Proofs', 'Episode Number in This Order']];
        // The Aired columns are days, written as the CSV file of Media Server writes its days.
        $dates = $this->dates->create();
        foreach ($compared['rows'] as $row) {
            $rows[] = [$compared['title'], $row->number, $row->name, $dates->isoDay($row->date), $row->orderNumber, $row->orderName, $dates->isoDay($row->orderDate), $row->stateLabel(), implode(', ', $row->proofs), $row->fit?->label() ?? ''];
        }

        // Named after the series and the order it compares, so two exports in a row keep apart.
        $line = array_find($compared['lines'], static fn(EpisodeOrderLine $line): bool => $line->service === $compared['service'] && $line->value === $compared['value']);

        return self::csv($rows, ContentDisposition::fileName($compared['title'] . ' - ' . $compared['provider'] . ($line === null ? '' : ' ' . $line->label), 'csv', 'episodes-' . $titleId));
    }

    /**
     * GET /ui/metadata-matches/wrong-episodes.csv, each file a media server shows wrong in the series
     * of a half of Media Server: No Match, `group`, narrowed by the page's search or to one series.
     */
    public function exportWrong(Request $request): Response
    {
        $half = EpisodeOrderGroup::tryFrom($request->getStringQuery('group'));
        $half = $half?->offersWays() === true ? $half : EpisodeOrderGroup::Switch;
        $titleId = $request->getIntQuery('title') > 0 ? $request->getIntQuery('title') : null;
        $kinds = $this->wrong->kinds();
        $series = $this->orders->serverPage($half, $kinds, -1, 0, TitleSearch::of($request->getStringQuery('q')), $titleId)->log($this->resultHandler, __METHOD__);
        if ($series->isFailure()) {
            return Response::html(self::errorLine('The files could not be read.'), 500);
        }
        $ids = array_map(static fn(EpisodeOrderReviewRow $row): int => $row->titleId, $series->getValue()['rows']);
        $read = $ids === [] ? Result::successWithArray([]) : $this->wrong->page($kinds, -1, 0, series: ShownEpisodeSeries::only($ids))->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Response::html(self::errorLine('The files could not be read.'), 500);
        }
        $dates = $this->dates->create();
        $rows = [['Group', 'Series', 'Year', 'File', 'File Holds', 'Media Server', 'Kind', 'It Shows', 'It Dates It', 'Since']];
        foreach ($read->getValue() as ['row' => $row]) {
            $rows[] = [$half->label(), $row->title, $row->year, $row->numberLabel(), $row->holds, $row->connectionName, $row->kind->label(), $row->shows, $dates->isoDay($row->showsDate), $dates->logLine($row->since, '')];
        }

        return self::csv($rows, self::csvName(MatchesViewName::half(MatchesArea::Servers, $half)));
    }

    /**
     * What choosing an order did, as a notice.
     *
     * @param Result<EpisodeOrderPanel> $chosen
     * @return Result<string>
     */
    private static function used(Result $chosen): Result
    {
        return match (true) {
            $chosen->isFailure() => $chosen,
            // The choice is saved, and the line says why its episodes are not fetched yet.
            $chosen->getValue()->noticeIsError => Result::dependencyFailure($chosen->getValue()->notice, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class)),
            default => Result::successWithString($chosen->getValue()->notice),
        };
    }

    /**
     * Runs one action on a series from a row of Metadata Matches. From a card of Episode Matching
     * the card is drawn again with what the action did, and elsewhere the row becomes a line saying
     * what the action did.
     *
     * @param callable(int): Result<string> $action
     */
    private function act(Request $request, callable $action): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }
        $done = $action($titleId)->log($this->resultHandler, __METHOD__);
        if ($done->isFailure()) {
            $this->logger->notice('An episode order action failed title=' . $titleId . ' error=' . $done->getMessage(), LogCategory::forClass(self::class));
        }
        if ($request->getStringInput('from') === 'review') {
            return $this->card($titleId, $request->getStringInput('card_order'), $done->isSuccess() ? $done->getValue() : ReaderMessage::of($done), $done->isFailure(), null, viewGroup: $request->getStringInput('view_group'));
        }

        return $this->matchesChanged->answer(Response::html($this->viewRenderer->render('partials/review-matches-done.php', [
            'notice' => $done->isSuccess() ? $done->getValue() : ReaderMessage::of($done),
            'failed' => $done->isFailure(),
            'titleId' => $titleId,
            'undo' => null,
        ])));
    }

    private function tabResponse(Request $request, int $titleId): Response
    {
        $row = $this->orders->rowFor($titleId)->log($this->resultHandler, __METHOD__);
        if ($row->isFailure()) {
            return Response::html(self::errorLine('The episode orders could not be read.'));
        }
        // What the servers show wrong only adds a warning, so a failed read is logged and left out.
        $wrong = $this->wrong->noticeFor($titleId)->log($this->resultHandler, __METHOD__);

        return Response::html($this->viewRenderer->render('partials/media-detail/episode-orders.php', [
            'titleId' => $titleId,
            'row'     => $row->getValue(),
            'wrong'   => $wrong->isSuccess() ? $wrong->getValue() : '',
            'serverHalf' => EpisodeOrderGroup::tryFrom($this->serverHalfOf($titleId) ?? ''),
            'dates'   => $this->dates->forBrowser((string) $request->getHeader('Accept-Language', '')),
        ]));
    }

    private function compareResponse(Request $request, int $titleId, string $service, string $order, bool $bodyOnly): Response
    {
        $read = $this->orders->compare($titleId, $service, $order, $this->browserDates($request))->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Response::html(self::errorLine(ReaderMessage::of($read)), $read->isInvalidArgumentFailure() ? 404 : 500);
        }

        // The filter the list opens on, from the card's warning, or the one pressed when an answer drew it again.
        $fit = $request->getStringQuery('fit') !== '' ? $request->getStringQuery('fit') : $request->getStringInput('fit');

        return Response::html($this->viewRenderer->render($bodyOnly ? 'partials/episode-compare-body.php' : 'partials/episode-compare-modal.php', [
            'titleId'  => $titleId,
            'art'      => $bodyOnly ? null : $this->titleArt->forTitle($titleId, $read->getValue()['title']),
            'compared' => $read->getValue(),
            'bodyOnly' => $bodyOnly,
            'fit'      => $fit,
        ]));
    }

    /**
     * The footer of Compare Episodes drawn again after its Set in Tabularr or that one's Undo, with
     * what it did and, after Set in Tabularr, the Undo in the button's place.
     *
     * @param array<string, string>|null $undo
     */
    private function compareFooter(Request $request, int $titleId, string $service, string $order, string $notice, bool $failed, ?array $undo): Response
    {
        $read = $this->orders->compare($titleId, $service, $order, $this->browserDates($request))->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Response::html(self::errorLine(ReaderMessage::of($read)), $read->isInvalidArgumentFailure() ? 404 : 500);
        }

        return Response::html($this->viewRenderer->render('partials/episode-compare-footer.php', [
            'titleId'      => $titleId,
            'compared'     => $read->getValue(),
            'footerNotice' => $notice,
            'footerFailed' => $failed,
            'footerUndo'   => $undo,
        ]));
    }

    /** The dates the browser reads, which the media servers' sentences in Compare Episodes name. */
    private function browserDates(Request $request): DateFormatter
    {
        return $this->dates->forBrowser((string) $request->getHeader('Accept-Language', ''));
    }

    /** @param list<list<string|int|float|null>> $rows */
    private static function csv(array $rows, string $name): Response
    {
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            return Response::html(self::errorLine('The CSV file could not be written.'), 500);
        }
        $csv = new CsvWriter($stream);
        foreach ($rows as $row) {
            $csv->writeRow($row);
        }
        if ($csv->finish()->isFailure()) {
            fclose($stream);

            return Response::html(self::errorLine('The CSV file could not be written.'), 500);
        }
        rewind($stream);
        $body = (string) stream_get_contents($stream);
        fclose($stream);

        return new Response($body, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => ContentDisposition::attachment(str_ends_with($name, '.csv') ? $name : $name . '.csv'),
            'Cache-Control'       => 'no-store',
        ]);
    }

    /**
     * The name of the CSV file of a view of Metadata Matches: the view's name outside the Matches
     * list, which leads with its area, as lowercase words joined by hyphens, such as
     * `media-server-no-match-wrong-order.csv` for Media Server: No Match (Wrong Order), so the files
     * of the two areas are named alike and two files of different views never share a name.
     */
    private static function csvName(string $viewName): string
    {
        return TitlePage::slug($viewName) . '.csv';
    }

    private static function errorLine(string $message): string
    {
        return EmptyState::line($message, Icon::ErrorAlert, error: true, attributes: ['role' => 'alert']);
    }
}
