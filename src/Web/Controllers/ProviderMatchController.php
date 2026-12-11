<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\MetadataProviderFailure;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Config\Icon;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\CompareSide;
use App\Web\Presenters\ConfirmedMatchDifferences;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesFigures;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesOverviewModel;
use App\Web\Presenters\ReviewMatchDetails;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\ViewEscape;
use App\Web\Security\CsrfService;
use App\Web\Services\CompareProviders;
use App\Web\Services\MatchesOverview;
use App\Web\Services\MovedTitleReview;
use App\Web\Services\ProviderMatchesNotifier;
use App\Web\Services\ProviderMatchReview;
use App\Web\Services\TitleModalArt;
use App\Web\Templating\ViewRenderer;

/**
 * Metadata Matches, the Metadata Matches dialog with its match block, Search Match and the actions
 * on a match.
 *
 * An action answers with the part it was taken from: a row of Metadata Matches becomes a line
 * saying what happened, and the match block is drawn again with the same line. Either answer
 * raises `provider-matches-changed`, which refreshes the counts of the tab that acted, and tells
 * every other open page through Mercure, so their counts follow too. None of these routes is
 * public.
 */
final class ProviderMatchController
{
    /** The event an action raises so the top bar count follows. */
    public const string CHANGED_EVENT = ProviderMatchesNotifier::EVENT;

    public function __construct(
        private readonly ProviderMatchReview $review,
        private readonly ViewRenderer $viewRenderer,
        private readonly CsrfService $csrfService,
        private readonly MercureSettings $mercureSettings,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly MovedTitleReview $moved,
        private readonly MatchesOverview $overview,
        private readonly CompareProviders $compare,
        private readonly TitleModalArt $titleArt,
        private readonly ProviderMatchesNotifier $matchesChanged,
    ) {}

    /**
     * GET /metadata-matches, the overview, the first item of the Matches list. An address of the
     * page from before each area had its own, which names a view, is sent on to that view's area,
     * and one that names a view that is not there to No Match with the name it asked for.
     */
    public function page(Request $request): Response
    {
        if ($request->getStringQuery('view') !== '') {
            return Response::redirect($this->query($request, null)->askedUrl());
        }
        $read = $this->overview->page(null);
        $body = $this->viewRenderer->render('pages/review-matches/overview.php', ['matches' => $read]);

        return $this->layout('Metadata Matches', $body, $read['menu'] ?? null, $read['figures'] ?? null);
    }

    /**
     * GET /metadata-matches/{area}, one area of Metadata Matches. An address that names no view opens
     * the area's first view that has something waiting, or its first view when nothing waits. An
     * address that names a view that is not there opens No Match in Title Matching, and keeps the name
     * it asked for, so the page says which view it was and why it is not there.
     */
    public function area(Request $request): Response
    {
        $area = MatchesArea::tryFrom(Cast::toString($request->getRouteParam('area')));
        if ($area === null) {
            return Response::html(self::errorLine('Metadata Matches has no such area.'), 404);
        }
        $read = $this->overview->page(null);
        $query = $this->query($request, $read === null ? [$area === MatchesArea::Compare ? ReviewMatchesQuery::COMPARE_TITLES : ReviewMatchesQuery::NOT_FOUND, ''] : $read['menu']->firstWaiting($area));
        // Media Server: No Match narrowed to one series opens on the half the series is in, and the address follows it.
        if ($query->area() !== $area || ($query->isWrong() && $query->titleId !== null && $request->getStringQuery('group') !== $query->group)) {
            return Response::redirect($query->askedUrl());
        }
        $menu = $read === null ? null : MatchesMenu::of($read['figures'], $read['overview'], $query);
        $review = $this->pageModel($query);
        $body = $this->viewRenderer->render('pages/review-matches/index.php', [
            'review' => $review,
            'query'  => $query->withPage(Cast::toInt($review['page'])),
            'menu'   => $menu,
            'suggestionHtml' => self::suggestionHtml($read, $query, $menu),
        ]);

        return $this->layout('Metadata Matches: ' . $query->heading(), $body, $menu, $read['figures'] ?? null);
    }

    /**
     * GET /partials/metadata-matches/menu, the Matches list and its tabs drawn again after a
     * decision or a scan, with the view the query names marked, or the overview when it names none.
     * On an area, the area's Suggested line comes along, because its count follows the same
     * decisions, and on the overview the cards come along, so the figures are counted once for
     * the list and the cards.
     */
    public function menu(Request $request): Response
    {
        $read = $this->overview->page(null);
        $query = $request->getStringQuery('view') === '' ? null : $this->query($request, null);
        $menu = $read === null ? null : MatchesMenu::of($read['figures'], $read['overview'], $query);

        return Response::html($this->viewRenderer->render('partials/review-matches-menu.php', [
            'menu'       => $menu,
            'withTabs'   => true,
            'suggestionHtml' => $query === null ? null : self::suggestionHtml($read, $query, $menu),
            'withOverview' => $query === null,
            'matches'      => $read,
        ]));
    }

    /**
     * The Suggested line of the area a query names: the suggestion of the area's card on the
     * overview, or for Compare Providers, which has no card, the sentence of the side it shows.
     * The line shows only while it points to another view than the one on screen, because on the
     * view it describes it would only repeat the view's own heading and count, and it ends with a
     * button that opens the view it counts, through {@see MatchesMenu::suggestionHtml()}. Hidden
     * belongs to no area, so it shows none.
     *
     * @param array{figures: MatchesFigures, overview: MatchesOverviewModel, menu: MatchesMenu}|null $read
     */
    private static function suggestionHtml(?array $read, ReviewMatchesQuery $query, ?MatchesMenu $menu): string
    {
        if ($read === null || $query->isHidden()) {
            return '';
        }
        $area = $query->area();
        if ($area === MatchesArea::Compare) {
            $compare = $read['figures']->compare;
            [$suggestion, $opens] = [$compare?->suggestion($query->side) ?? '', $compare?->opens($query->side) ?? []];
        } else {
            $step = $read['overview']->step($area);
            [$suggestion, $opens] = [$step->suggestion, $step->opens];
        }

        // The two halves of a No Match page are one page, so the line that opens either half is on it on both.
        $halves = EpisodeOrderGroup::tryFrom($opens[1] ?? '')?->offersWays() === true && EpisodeOrderGroup::tryFrom($query->group)?->offersWays() === true;
        $onIt = $opens === [$query->view, $query->group] || (($opens[0] ?? '') === $query->view && ($halves || $query->isNotFound()));
        if ($onIt || $suggestion === '') {
            return '';
        }

        return $menu?->suggestionHtml($suggestion, $opens) ?? '<span class="pm-suggestion__text">' . ViewEscape::escape($suggestion) . '</span>';
    }

    /** The layout around a Metadata Matches page, with the Matches list in the sidebar. */
    /** The page in the layout, whose top bar counts Metadata Matches from the figures the page read. */
    private function layout(string $title, string $body, ?MatchesMenu $menu, ?MatchesFigures $figures): Response
    {
        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle'       => $title,
            'contentHtml'     => $body,
            'activeNav'       => 'review-matches',
            'matchesMenuHtml' => $this->viewRenderer->render('partials/review-matches-menu.php', ['menu' => $menu, 'withTabs' => false]),
            'matchesFigures'  => $figures,
            'topSearchValue'  => '',
            'csrfToken'       => $this->csrfService->ensureSessionToken(),
            'mercureUrl'      => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]));
    }

    /**
     * GET /partials/metadata-matches, one page of a view. The answer puts the page's own address
     * in the address bar, so a reload and Back return to the same view, type and page.
     */
    public function content(Request $request): Response
    {
        $query = $this->query($request, null);
        $review = $this->pageModel($query);
        $shown = $query->withPage(Cast::toInt($review['page']));

        return Response::html($this->viewRenderer->render('partials/review-matches-content.php', [
            'review' => $review,
            'query'  => $shown,
        ]))->withHeader('HX-Push-Url', $shown->url());
    }

    /**
     * GET /partials/metadata-matches/refresh, the same page drawn again after a decision or a scan.
     * The page takes only its counts and pager from it, so each view's count, the total and the
     * top bar agree while the rows a person has not reached stay where they are. The address bar
     * does not move.
     */
    public function refresh(Request $request): Response
    {
        $query = $this->query($request, null);
        $review = $this->pageModel($query);

        return Response::html($this->viewRenderer->render('partials/review-matches-content.php', [
            'review' => $review,
            'query'  => $query->withPage(Cast::toInt($review['page'])),
        ]));
    }

    /**
     * GET /partials/ctx-dialog/metadata-matches?title_id=1, the Metadata Matches dialog of one
     * title, which draws its match block under the title's artwork, with each candidate's Details
     * as Metadata Matches draws them.
     */
    public function dialog(Request $request): Response
    {
        $titleId = $request->getIntQuery('title_id');
        if ($titleId < 1) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }
        $states = $this->review->states($titleId)->log($this->resultHandler, __METHOD__);
        if ($states->isFailure()) {
            return Response::html(self::errorLine('The match state could not be read.'), 500);
        }

        return Response::html($this->viewRenderer->render('partials/ctx-dialog-metadata-matches.php', [
            'titleId' => $titleId,
            'states'  => $states->getValue(),
            'art'     => $this->titleArt->forTitle($titleId),
            'names'   => $this->review->otherNames($titleId),
            'detailsByService' => $this->detailsOf($titleId, $states->getValue()),
        ]));
    }

    /** GET /partials/title/{id}/provider-match, the match block drawn again on its own. */
    public function block(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }

        return $this->blockResponse($titleId, '', false);
    }

    /**
     * GET /partials/title/{id}/rematch, the candidates a search by name, id or address finds, or
     * the line that says why the search could not be made or got no answer.
     */
    public function rematch(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }
        $service = $request->getStringQuery('service');
        $found = $this->review->search($titleId, $service, $request->getStringQuery('q'))->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            // The line is the search's answer, which the results area shows, and the page swaps in no answer that has an error status.
            return Response::html(self::errorLine(ReaderMessage::of($found)));
        }

        $kind = MediaKind::tryFrom($request->getStringQuery('kind'));
        $details = null;
        if ($kind !== null) {
            $read = $this->review->details($titleId, $service, $kind)->log($this->resultHandler, __METHOD__);
            $details = $read->isSuccess() ? $read->getValue() : null;
        }

        return Response::html($this->viewRenderer->render('partials/provider-match-candidates.php', [
            'titleId'    => $titleId,
            'service'    => $service,
            'titleKind'  => $request->getStringQuery('kind'),
            'posters'    => $this->review->hasPosters($service),
            'candidates' => $found->getValue(),
            'from'       => self::from($request),
            'empty'      => 'Nothing found. Try another name, the year, or the ID from the provider\'s site.',
            'details'    => $details,
        ]));
    }

    /**
     * POST /ui/title/{id}/provider-match, confirming a candidate. The row of Metadata Matches, or
     * the match block of the dialog, then lists where the confirmed record and what Tabularr knows
     * of the title disagree, which is read before the decision because the decision forgets the
     * candidates it was read from.
     */
    public function confirm(Request $request): Response
    {
        $providerId = $request->getStringInput('provider_id');
        $titleId = $request->getRouteId();
        $differences = $titleId === null ? null : $this->differences($titleId, $request->getStringInput('service'), $providerId);

        return $this->act($request, fn(int $titleId, string $service): Result => $this->review->confirm($titleId, $service, $providerId, $differences->record ?? ''), $differences);
    }

    /**
     * Where the record of a candidate and the title disagree, or null when the record holds
     * nothing to compare. A read that failed is told apart from that, because the person is told
     * which provider gave no record and why, while a record with nothing to compare says nothing.
     */
    private function differences(int $titleId, string $service, string $providerId): ?ConfirmedMatchDifferences
    {
        $read = $this->review->differences($titleId, $service, $providerId)->log($this->resultHandler, __METHOD__);
        if ($read->isSuccess()) {
            return $read->getValue();
        }
        if ($read->isNoOp()) {
            return null;
        }
        $reason = $read->getFailureReason();

        return ConfirmedMatchDifferences::unread($service, ProviderMatchReview::label($service), $reason instanceof MetadataProviderFailure ? $reason : null);
    }

    /**
     * Each provider's Details for the title, by provider type, for the providers whose candidates
     * the match block lists, so a candidate in the dialog opens what it opens on Metadata Matches.
     * A provider whose Details could not be read draws its candidates without them.
     *
     * @param list<array{service: string, titleKind: string, state: string, candidates: list<MatchCandidate>}> $states
     * @return array<string, ReviewMatchDetails>
     */
    private function detailsOf(int $titleId, array $states): array
    {
        $out = [];
        foreach ($states as $entry) {
            $kind = MediaKind::tryFrom($entry['titleKind']);
            if ($entry['state'] !== 'review' || $entry['candidates'] === [] || $kind === null) {
                continue;
            }
            $read = $this->review->details($titleId, $entry['service'], $kind)->log($this->resultHandler, __METHOD__);
            if ($read->isSuccess()) {
                $out[$entry['service']] = $read->getValue();
            }
        }

        return $out;
    }

    /** POST /ui/title/{id}/not-on-provider. */
    public function notOnProvider(Request $request): Response
    {
        return $this->act($request, fn(int $titleId, string $service): Result => $this->review->markNotOnProvider($titleId, $service));
    }

    /** POST /ui/title/{id}/provider-match/clear, clearing a person's decision. */
    public function clear(Request $request): Response
    {
        // On Set by You a cleared title leaves the view, so the page is drawn again in place.
        return $this->act($request, fn(int $titleId, string $service): Result => $this->review->clear($titleId, $service), refills: $request->getStringInput('refill') === '1', takesOff: false);
    }

    /** POST /ui/title/{id}/provider-match/hide, hiding a title from Metadata Matches for a provider. */
    public function hide(Request $request): Response
    {
        return $this->act($request, fn(int $titleId, string $service): Result => $this->review->setHidden($titleId, $service, true), refills: true);
    }

    /** POST /ui/title/{id}/provider-match/unhide. */
    public function unhide(Request $request): Response
    {
        return $this->act($request, fn(int $titleId, string $service): Result => $this->review->setHidden($titleId, $service, false), refills: true);
    }

    /** POST /ui/moved-titles/{id}/keep-one, folding a pair on Moved into its old title. */
    public function keepOne(Request $request): Response
    {
        return $this->actOnPair($request, fn(int $pairId): Result => $this->moved->keepOne($pairId));
    }

    /** POST /ui/moved-titles/{id}/keep-both, keeping both titles of a pair on Moved. */
    public function keepBoth(Request $request): Response
    {
        return $this->actOnPair($request, fn(int $pairId): Result => $this->moved->keepBoth($pairId));
    }

    /**
     * POST /ui/metadata-matches/search-missing, queuing a provider's Missing pass from its Missing
     * view. The answer is the button with a line saying what was queued.
     */
    public function searchMissing(Request $request): Response
    {
        $service = $request->getStringInput('service');
        $done = $this->review->searchMissing($service)->log($this->resultHandler, __METHOD__);

        return Response::html($this->viewRenderer->render('partials/review-matches-search.php', [
            'service' => $service,
            'label'   => ProviderMatchReview::label($service),
            'notice'  => $done->isSuccess() ? $done->getValue() : ReaderMessage::of($done),
            'failed'  => $done->isFailure(),
        ]));
    }

    /** GET /ui/provider-match/poster, a candidate's poster served from this origin. */
    public function poster(Request $request): Response
    {
        $image = $this->review->poster($request->getStringQuery('service'), $request->getStringQuery('path'));
        if ($image === null) {
            return new Response('Poster not found.', 404, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'private, max-age=3600']);
        }

        return new Response($image->body, 200, ['Content-Type' => $image->contentType, 'Cache-Control' => 'private, max-age=86400']);
    }

    /**
     * Runs one action and answers with the part it came from.
     *
     * @param callable(int, string): Result<string> $action
     * @param ConfirmedMatchDifferences|null $differences Where a confirmed record and the title disagree, which a row of Metadata Matches and the dialog's match block list after Confirm.
     * @param bool $takesOff Whether the action, when it succeeds, takes the title off the view it was on, so every other tab takes its card away.
     * @param bool $refills Whether the action takes the title off the page of a view, as Hide and Unhide do, so a success there draws the same page again in place rather than a line in the row.
     */
    private function act(Request $request, callable $action, ?ConfirmedMatchDifferences $differences = null, bool $refills = false, bool $takesOff = true): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }
        $service = $request->getStringInput('service');
        $done = $action($titleId, $service)->log($this->resultHandler, __METHOD__);
        if ($done->isFailure()) {
            $this->logger->notice('A match action failed title=' . $titleId . ' service=' . $service . ' error=' . $done->getMessage(), LogCategory::forClass(self::class));
        }
        $notice = $done->isSuccess() ? $done->getValue() : ReaderMessage::of($done);
        $tookOff = $takesOff && $done->isSuccess() ? [$titleId] : [];

        if (self::from($request) === 'review') {
            if ($refills && $done->isSuccess()) {
                return $this->matchesChanged->refill(Response::html(''), $tookOff);
            }
            $html = $this->viewRenderer->render('partials/review-matches-done.php', [
                'notice'      => $notice,
                'failed'      => $done->isFailure(),
                'differences' => $differences,
            ]);

            return $this->matchesChanged->answer(Response::html($html), $tookOff);
        }

        return $this->matchesChanged->answer($this->blockResponse($titleId, $notice, $done->isFailure(), $differences), $tookOff);
    }

    /**
     * Runs one action on a pair of Moved and answers with the line that replaces its row.
     *
     * @param callable(int): Result<string> $action
     */
    private function actOnPair(Request $request, callable $action): Response
    {
        $pairId = $request->getRouteId();
        if ($pairId === null) {
            return Response::html(self::errorLine('Invalid pair ID.'), 400);
        }
        $done = $action($pairId)->log($this->resultHandler, __METHOD__);
        if ($done->isFailure()) {
            $this->logger->notice('A moved title action failed pair=' . $pairId . ' error=' . $done->getMessage(), LogCategory::forClass(self::class));
        }

        return $this->matchesChanged->answer(Response::html($this->viewRenderer->render('partials/review-matches-done.php', [
            'notice' => $done->isSuccess() ? $done->getValue() : ReaderMessage::of($done),
            'failed' => $done->isFailure(),
        ])));
    }

    private function blockResponse(int $titleId, string $notice, bool $failed, ?ConfirmedMatchDifferences $differences = null): Response
    {
        $states = $this->review->states($titleId)->log($this->resultHandler, __METHOD__);
        if ($states->isFailure()) {
            return Response::html(self::errorLine('The match state could not be read.'), 500);
        }

        return Response::html($this->viewRenderer->render('partials/provider-match-block.php', [
            'titleId' => $titleId,
            'states'  => $states->getValue(),
            'notice'  => $notice,
            'failed'  => $failed,
            'names'   => $this->review->otherNames($titleId),
            'differences' => $differences,
            'detailsByService' => $this->detailsOf($titleId, $states->getValue()),
        ]));
    }

    /** @return array<string, mixed> */
    private function pageModel(ReviewMatchesQuery $query): array
    {
        if ($query->isCompare()) {
            $compared = $this->compare->page($query)->log($this->resultHandler, __METHOD__);

            return $compared->isSuccess()
                ? $compared->getValue() + ['error' => '']
                : ['titles' => [], 'records' => [], 'seasons' => [], 'names' => ['other' => 0, 'none' => 0], 'undecided' => 0, 'total' => 0, 'whole' => 0, 'page' => 1, 'pages' => 1, 'available' => true, 'error' => ReaderMessage::of($compared)];
        }
        $read = $this->review->page($query)->log($this->resultHandler, __METHOD__);

        return ($read->isSuccess()
            ? $read->getValue() + ['error' => '']
            : ['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'wrong' => [], 'groups' => [], 'series' => '', 'total' => 0, 'page' => 1, 'pages' => 1, 'error' => ReaderMessage::of($read)])
            + ['matching' => $this->review->matchingIsOn()];
    }

    /**
     * The query a request asks for, with the view and group given here when the address names no
     * view. A view of Media Server Matching that is narrowed to one series becomes the view that
     * lists that series' files, whichever of the two the address names, and No Match and Hidden open
     * on the half or the group that lists something when the address names none.
     *
     * @param array{0: string, 1: string}|null $start The view and group to start on.
     */
    private function query(Request $request, ?array $start): ReviewMatchesQuery
    {
        if ($start !== null && $request->getStringQuery('view') === '') {
            $started = new ReviewMatchesQuery(
                $start[0],
                $request->getStringQuery('type'),
                1,
                $request->getIntQuery('page_size', SettingsRegistry::METADATA_PROVIDER_REVIEW_PAGE_ROWS),
                $this->review->missingProviders(),
                $start[1],
                null,
                $request->getStringQuery('q'),
                $this->review->startTypes(),
                CompareSide::tryFrom($request->getStringQuery('has')),
            );

            return $started->isNotFound() && $started->group === '' ? $started->withGroup($this->review->noMatchGroup()) : $started;
        }
        $query = ReviewMatchesQuery::fromRequest($request, $this->review->missingProviders(), $this->review->startTypes());
        if ($query->isNotFound() && $query->group === '') {
            return $query->withGroup($this->review->noMatchGroup());
        }
        if ($query->isHidden() && $query->group === '') {
            return $query->withGroup($this->review->hiddenGroup());
        }
        if (!$query->isWrong() || $query->titleId === null) {
            return $query;
        }
        $half = $this->review->serverHalfOf($query->titleId);

        return $half === '' || $half === $query->group ? $query : $query->withGroup($half);
    }

    /** Where an action was taken: `review` for a row of Metadata Matches, else the Match block. */
    private static function from(Request $request): string
    {
        return $request->getStringInput('from') === 'review' ? 'review' : 'detail';
    }

    private static function errorLine(string $message): string
    {
        return EmptyState::line($message, Icon::ErrorAlert, error: true, attributes: ['role' => 'alert']);
    }
}
