<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Model\MediaKind;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\ImageCache\CoverImage;
use App\Library\Identity\MediaTitleMovePair;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchCandidateFacts;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\Matching\MatchSignal;
use App\MetadataProvider\MetadataProviderFailure;
use App\Realtime\Mercure\Events\ProviderMatchesChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Config\AppDestination;
use App\Web\Controllers\ProviderMatchController;
use App\Web\Http\Request;
use App\Web\Presenters\ConfirmedMatchDifferences;
use App\Web\Presenters\MatchesFigures;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesOverviewModel;
use App\Web\Presenters\MovedTitleRow;
use App\Web\Presenters\ReviewMatchDetails;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\ReviewMatchRow;
use App\Web\Security\CsrfService;
use App\Web\Services\CompareProviders;
use App\Web\Services\MatchesOverview;
use App\Web\Services\MovedTitleReview;
use App\Web\Services\ProviderMatchesNotifier;
use App\Web\Services\ProviderMatchReview;
use App\Web\Services\TitleModalArt;
use App\Web\Services\TopbarPagesNotifier;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Metadata Matches and the Match block over their real views: what each action answers with,
 * the event it raises, and what a candidate shows.
 */
final class ProviderMatchControllerTest extends TestCase
{
    public function testAnActionOnReviewMatchesReplacesItsRowWithWhatItDid(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('confirm')->willReturn(Result::successWithString('Confirmed. TMDB fetches this title in the background.', '', LogLevel::Debug));
        $review->method('differences')->willReturn(Result::runtimeFailure('TMDB did not answer.'));

        $response = $this->controller($review)->confirm($this->post(['service' => 'themoviedb', 'provider_id' => '949', 'from' => 'review']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(ProviderMatchController::CHANGED_EVENT, $response->getHeaders()['HX-Trigger'] ?? null);
        self::assertStringContainsString('data-match-target', $response->getBody());
        self::assertStringContainsString('Confirmed. TMDB fetches this title in the background.', $response->getBody());
        self::assertStringContainsString('inline-status--success', $response->getBody());
    }

    /**
     * After Confirm, the row is a box in the success tone laid out as the candidate it confirmed:
     * the record's poster, its name and year, the line that says what the Confirm did, and the table
     * of where the record and what Tabularr knows of the title disagree, laid out as the Details
     * table is, headed Signal, with an Edit on TMDB button on each row that opens the provider's
     * edit page for that kind of data.
     */
    public function testConfirmShowsWhereTheRecordAndTheTitleDisagree(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('differences')->willReturn(Result::successWithObject(new ConfirmedMatchDifferences('themoviedb', 'TMDB', [
            ['what' => 'TVDB ID', 'title' => '334824', 'candidate' => 'None', 'match' => '', 'fix' => 'https://www.themoviedb.org/tv/70523/edit?active_nav_item=external_ids', 'note' => '', 'titleLinks' => [['label' => 'TVDB', 'id' => '334824', 'url' => 'https://thetvdb.com/dereferrer/series/334824', 'gone' => false]], 'candidateLinks' => []],
        ], record: 'Dark (2017)', posterPath: '/dark.jpg')));
        $review->method('confirm')->willReturn(Result::successWithString('Confirmed. TMDB fetches this title in the background.', '', LogLevel::Debug));
        $agrees = self::createStub(ProviderMatchReview::class);
        $agrees->method('differences')->willReturn(Result::successWithObject(new ConfirmedMatchDifferences('themoviedb', 'TMDB', [], record: 'Dark (2017)')));
        $agrees->method('confirm')->willReturn(Result::successWithString('Confirmed. TMDB fetches this title in the background.', '', LogLevel::Debug));

        $body = $this->controller($review)->confirm($this->post(['service' => 'themoviedb', 'provider_id' => '70523', 'from' => 'review']))->getBody();
        $same = $this->controller($agrees)->confirm($this->post(['service' => 'themoviedb', 'provider_id' => '70523', 'from' => 'review']))->getBody();

        self::assertStringContainsString('<div class="callout callout--success pm-confirmed" role="status">', $body, 'The box is the success callout.');
        self::assertStringContainsString('<img src="/ui/provider-match/poster?service=themoviedb&amp;path=%2Fdark.jpg"', $body, 'The record\'s poster stands where the candidate\'s did.');
        self::assertStringContainsString('<p class="pm-candidate-head"><span class="pm-candidate-title"><bdi>Dark (2017)</bdi></span></p>', $body, 'The record\'s name heads the box where the candidate\'s did.');
        // The callout keeps a sentence's first word with the next one, so the line is found by its start.
        self::assertLessThan((int) strpos($body, 'Confirmed. TMDB'), (int) strpos($body, 'pm-candidate-title'));
        self::assertMatchesRegularExpression('~<div class="inline-status inline-status--success"><i[^>]*></i><span class="inline-status__text">Confirmed\. TMDB&nbsp;fetches this title in the background\.</span></div>~', $body, 'The line is in the success color.');
        self::assertLessThan((int) strpos($body, '<table class="pm-details pm-differences">'), (int) strpos($body, 'Confirmed. TMDB'));
        self::assertStringContainsString('<th scope="col">Signal</th>', $body, 'The table is headed as the candidate\'s Details are.');
        self::assertStringContainsString('media-panel-poster--empty pm-poster', $same, 'A record with no poster keeps the poster\'s place.');
        self::assertSame(1, preg_match('~<thead>(.*?)</thead>~s', $body, $head));
        self::assertStringContainsString('<span class="logo pm-details-mark" data-logo="tmdb" role="img" aria-label="TMDB"></span>', $head[1] ?? '');
        self::assertStringContainsString('<th scope="col"><span class="sr-only">Edit on TMDB</span></th>', $head[1] ?? '');
        self::assertStringNotContainsString('Fix', $body, 'The button is named as the Edit on TMDB of each candidate is.');
        self::assertMatchesRegularExpression('~<tr><th scope="row">TVDB ID</th>\s*<td class="pm-details-side"><span class="pm-id-line"><span class="copy-slot copy-slot--room copy-slot--line"><span><a class="pm-link" href="https://thetvdb\.com/dereferrer/series/334824"[^>]*>TVDB</a> 334824</span><button type="button" class="copy-slot__button" data-action="clipboard\.copy" data-copy-text="334824" data-tooltip="Copy the TVDB ID" aria-label="Copy the TVDB ID">.*?</button></span></span></td>.*?<td class="pm-details-side">None</td>.*?<a class="btn btn--xs btn--quiet btn--faint pm-site-edit" href="https://www\.themoviedb\.org/tv/70523/edit\?active_nav_item=external_ids" target="_blank" rel="noreferrer noopener" data-tooltip="Correct this record on TMDB for everybody"><i[^>]*></i> Edit on TMDB</a></td>~s', $body);
        self::assertStringNotContainsString('<table', $same);
        self::assertStringContainsString('TMDB agrees with everything Tabularr knows of this title.', $same);
    }

    /**
     * A confirm whose record could not be read says so under its notice, with the provider it
     * asked and why it got no record, while a record that holds nothing to compare says nothing,
     * so a person is never told that a comparison failed when there was none to make.
     */
    public function testAConfirmWhoseRecordCouldNotBeReadSaysWhyUnderItsNotice(): void
    {
        $confirmed = function (Result $read): string {
            $review = self::createStub(ProviderMatchReview::class);
            $review->method('differences')->willReturn($read);
            $review->method('confirm')->willReturn(Result::successWithString('Confirmed. TMDB fetches this title in the background.', '', LogLevel::Debug));

            return $this->controller($review)->confirm($this->post(['service' => 'themoviedb', 'provider_id' => '949', 'from' => 'review']))->getBody();
        };

        $unanswered = $confirmed(Result::runtimeFailure('No answer arrived from TMDB.', LogLevel::Debug)->withFailureReason(MetadataProviderFailure::Unreachable));
        $refused = $confirmed(Result::runtimeFailure('TMDB refused the key.', LogLevel::Debug)->withFailureReason(MetadataProviderFailure::KeyRefused));
        $local = $confirmed(Result::databaseFailure('The title could not be read.', LogLevel::Debug));
        $nothing = $confirmed(Result::noOp('The record of the candidate holds nothing to compare.', LogLevel::Debug));

        self::assertStringContainsString('<p class="pm-differences-none">TMDB did not answer, so its record could not be compared with this title.</p>', $unanswered);
        self::assertLessThan((int) strpos($unanswered, 'pm-differences-none'), (int) strpos($unanswered, 'Confirmed. TMDB fetches this title in the background.'));
        self::assertStringContainsString('TMDB refused the key, so its record could not be compared with this title.', $refused);
        self::assertStringContainsString('Tabularr could not compare TMDB&#039;s record with what it knows of this title.', $local);
        foreach ([$unanswered, $refused, $local, $nothing] as $body) {
            self::assertStringNotContainsString('<table', $body);
            self::assertStringNotContainsString('agrees with everything', $body);
        }
        self::assertStringNotContainsString('compare', $nothing, 'A record with nothing to compare says nothing.');
    }

    /**
     * The Metadata Matches dialog of a title draws what the page draws, from the same partials:
     * each candidate's Details behind its double chevron, and after Confirm the table of where the
     * record and the title disagree, with its Edit on TMDB column, under the line saying what it did.
     */
    public function testTheDialogCarriesEachCandidatesDetailsAndTheTableAfterConfirm(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('states')->willReturn(Result::successWithArray([
            ['state' => 'review', 'candidates' => [self::candidate(new MatchCandidateFacts('Heat', 1995, ['Heat'], true, 10200.0))]] + self::state('review', false),
        ]));
        $review->method('details')->willReturn(Result::successWithObject(
            new ReviewMatchDetails('themoviedb', 'TMDB', MediaKind::Movie, new MatchEvidence([], 10260.0), ['tvdb_id' => '2187'], ['tmdb_id' => 'TMDB', 'tvdb_id' => 'TheTVDB'], 'tmdb_id'),
        ));
        $review->method('differences')->willReturn(Result::successWithObject(new ConfirmedMatchDifferences('themoviedb', 'TMDB', [
            ['what' => 'Runtime', 'title' => '2h 51m', 'candidate' => '2h 50m', 'match' => '99%', 'fix' => 'https://www.themoviedb.org/movie/949/edit?active_nav_item=primary_facts', 'note' => '', 'titleLinks' => [], 'candidateLinks' => []],
        ], record: 'Heat (1995)')));
        $review->method('confirm')->willReturn(Result::successWithString('Confirmed. TMDB fetches this title in the background.', '', LogLevel::Debug));

        $dialog = $this->controller($review)->dialog(new Request('GET', '/partials/ctx-dialog/metadata-matches', ['title_id' => '1']))->getBody();
        $confirmed = $this->controller($review)->confirm($this->post(['service' => 'themoviedb', 'provider_id' => '949', 'from' => 'detail']))->getBody();

        self::assertStringContainsString('<button type="button" class="pm-candidate-toggle" aria-expanded="false" aria-label="Details of Heat (1995), TMDB 949"', $dialog);
        self::assertStringContainsString('<table class="pm-details pm-details--signals pm-details-only">', $dialog);
        self::assertStringContainsString('class="pm-block"', $confirmed, 'The dialog draws its match block again.');
        self::assertLessThan((int) strpos($confirmed, '<table class="pm-details pm-differences">'), (int) strpos($confirmed, 'Confirmed. TMDB'));
        self::assertStringContainsString('<span class="pm-candidate-title"><bdi>Heat (1995)</bdi></span>', $confirmed, 'The dialog draws the same box as the row.');
        self::assertStringContainsString('<th scope="col"><span class="sr-only">Edit on TMDB</span></th>', $confirmed);
        self::assertStringContainsString('href="https://www.themoviedb.org/movie/949/edit?active_nav_item=primary_facts"', $confirmed);
    }

    public function testAFailedActionSaysWhyInTheErrorTone(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('markNotOnProvider')->willReturn(Result::invalidArgumentFailure('The title is not a movie or a series.'));

        $response = $this->controller($review)->notOnProvider($this->post(['service' => 'themoviedb', 'from' => 'review']));

        self::assertStringContainsString('The title is not a movie or a series.', $response->getBody());
        self::assertStringContainsString('inline-status--error', $response->getBody());
    }

    public function testAnActionInTheDetailPanelDrawsTheBlockAgainWithItsNotice(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('clear')->willReturn(Result::successWithString('Cleared.', '', LogLevel::Debug));
        $review->method('states')->willReturn(Result::successWithArray([self::state('none', false)]));

        $response = $this->controller($review)->clear($this->post(['service' => 'themoviedb']));

        self::assertSame(ProviderMatchController::CHANGED_EVENT, $response->getHeaders()['HX-Trigger'] ?? null);
        self::assertStringContainsString('class="pm-block"', $response->getBody());
        self::assertStringContainsString('Cleared.', $response->getBody());
        self::assertStringContainsString('hx-post="/ui/title/1/not-on-provider"', $response->getBody());
        self::assertStringContainsString('hx-get="/partials/title/1/rematch"', $response->getBody());
    }

    public function testADecidedProviderOffersClearDecisionInPlaceOfNotOnProvider(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('states')->willReturn(Result::successWithArray([self::state('not_on_provider', true)]));

        $body = $this->controller($review)->block(new Request('GET', '/partials/title/1/provider-match', routeParams: ['id' => '1']))->getBody();

        self::assertStringContainsString('hx-post="/ui/title/1/provider-match/clear"', $body);
        self::assertStringNotContainsString('/not-on-provider', $body);
        self::assertStringContainsString('Not on Provider', $body);
    }

    /**
     * A provider matched by searching the title's name offers Confirm in its head, which posts
     * that ID exactly as Search Match's candidate of the same ID does, so the confirm that exists
     * decides it and its answer draws the block again in place. A match a source gave and a
     * confirmed one offer no Confirm.
     */
    public function testASearchMatchOffersConfirmThatPostsWhatSearchMatchsCandidatePosts(): void
    {
        $block = function (array $state): string {
            $review = self::createStub(ProviderMatchReview::class);
            $review->method('states')->willReturn(Result::successWithArray([$state]));

            return $this->controller($review)->block(new Request('GET', '/partials/title/1/provider-match', routeParams: ['id' => '1']))->getBody();
        };
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('search')->willReturn(Result::successWithArray([self::candidate()]));
        $found = $this->controller($review)->rematch(new Request('GET', '/partials/title/1/rematch', ['service' => 'themoviedb', 'q' => '949', 'from' => 'detail'], routeParams: ['id' => '1']))->getBody();
        $confirm = '~<button type="button" class="btn btn--sm btn--primary pm-confirm"\s+hx-post="(/ui/title/1/provider-match)" hx-vals="([^"]*)"\s+hx-target="closest \[data-match-target\]" hx-swap="outerHTML"~';

        $search = $block(['searchMatchId' => '949'] + self::state('matched', false));
        self::assertSame(1, preg_match($confirm, $found, $candidate), 'Search Match offers the candidate\'s Confirm.');
        self::assertSame(1, preg_match($confirm, $search, $offered), 'The search match offers Confirm.');
        self::assertSame(array_slice($candidate, 1), array_slice($offered, 1), 'Both post the same ID through the same confirm.');
        self::assertMatchesRegularExpression('~<span class="pm-service-actions">\s*<button type="button" class="btn btn--sm btn--primary pm-confirm"[^>]*data-tooltip="Confirms TMDB ID 949 as this title&#039;s match"><i[^>]*></i> Confirm</button>~', $search);
        self::assertStringContainsString('hx-post="/ui/title/1/not-on-provider"', $search, 'Not on TMDB stays beside it.');
        self::assertStringNotContainsString('pm-confirm', $block(self::state('matched', false)), 'A match a source gave offers no Confirm.');
        self::assertStringNotContainsString('pm-confirm', $block(self::state('matched', true)), 'A confirmed match offers no Confirm.');
    }

    /**
     * Metadata Matches, opened from an Edit submenu, draws the title's match block in a dialog of
     * its own: each provider's state, Not on Provider or Clear Decision, the candidates of a title
     * in review with Confirm, and Search Match, each acting on the block inside the dialog.
     */
    public function testMetadataMatchesDrawsTheMatchBlockInADialog(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('states')->willReturn(Result::successWithArray([
            self::state('matched', true),
            ['state' => 'review', 'service' => 'thetvdb', 'label' => 'TVDB', 'candidates' => [self::candidate()]] + self::state('review', false),
        ]));
        $review->method('details')->willReturn(Result::runtimeFailure('The Details could not be read.', LogLevel::Debug));

        $response = $this->controller($review)->dialog(new Request('GET', '/partials/ctx-dialog/metadata-matches', ['title_id' => '1']));
        $body = $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('role="dialog" aria-modal="true" aria-labelledby="metadata-matches-heading"', $body);
        self::assertStringContainsString('id="metadata-matches-heading">Metadata Matches</h2>', $body);
        self::assertStringContainsString('class="pm-block"', $body);
        self::assertStringContainsString('hx-post="/ui/title/1/provider-match/clear"', $body, 'The matched provider offers Clear Decision.');
        self::assertStringContainsString('hx-post="/ui/title/1/not-on-provider"', $body, 'The provider in review offers Not on Provider.');
        self::assertStringContainsString('class="pm-candidates"', $body);
        self::assertStringContainsString('&quot;provider_id&quot;:&quot;949&quot;', $body, 'A candidate offers Confirm.');
        self::assertSame(2, substr_count($body, 'class="pm-rematch"'), 'Each provider can be searched again.');
    }

    public function testMetadataMatchesWithoutATitleSaysSo(): void
    {
        $response = $this->controller(self::createStub(ProviderMatchReview::class))->dialog(new Request('GET', '/partials/ctx-dialog/metadata-matches'));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Invalid title ID.', $response->getBody());
    }

    public function testRematchShowsEachCandidateWithItsPosterScoreAndConfirm(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('search')->willReturn(Result::successWithArray([self::candidate()]));
        $review->method('hasPosters')->willReturn(true);
        $review->method('details')->willReturn(Result::successWithObject(new ReviewMatchDetails('themoviedb', 'TMDB', MediaKind::Movie, new MatchEvidence(), [], [], 'tmdb_id')));

        $body = $this->controller($review)->rematch(new Request('GET', '/partials/title/1/rematch', ['service' => 'themoviedb', 'kind' => 'movie', 'q' => 'Heat', 'from' => 'review'], routeParams: ['id' => '1']))->getBody();

        self::assertStringContainsString('Heat (1995)', $body);
        self::assertStringContainsString('Score 91%', $body);
        self::assertStringContainsString('Title 100%', $body);
        self::assertStringNotContainsString('Seasons', $body, 'A movie has no seasons, so its candidates list no Seasons signal.');
        self::assertStringContainsString('src="/ui/provider-match/poster?service=themoviedb&amp;path=%2Fheat.jpg"', $body);
        self::assertStringContainsString('href="https://www.themoviedb.org/movie/949"', $body);
        self::assertStringContainsString('&quot;provider_id&quot;:&quot;949&quot;', $body);
        self::assertStringContainsString('&quot;from&quot;:&quot;review&quot;', $body);
    }

    public function testRematchCarriesEachCandidatesDetailsOnThePageAndInTheDialog(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('search')->willReturn(Result::successWithArray([self::candidate(new MatchCandidateFacts('Heat', 1995, ['Heat'], true, 10200.0))]));
        $review->method('details')->willReturn(Result::successWithObject(
            new ReviewMatchDetails('themoviedb', 'TMDB', MediaKind::Movie, new MatchEvidence([], 10260.0), ['tvdb_id' => '2187'], ['tmdb_id' => 'TMDB', 'tvdb_id' => 'TheTVDB'], 'tmdb_id'),
        ));
        $request = static fn(string $from): Request => new Request('GET', '/partials/title/1/rematch', ['service' => 'themoviedb', 'kind' => 'movie', 'from' => $from], routeParams: ['id' => '1']);

        $onPage = $this->controller($review)->rematch($request('review'))->getBody();
        $inDialog = $this->controller($review)->rematch($request('detail'))->getBody();

        foreach (['page' => $onPage, 'dialog' => $inDialog] as $where => $body) {
            self::assertStringContainsString('<table class="pm-details pm-details--signals pm-details-only">', $body, $where);
            self::assertStringContainsString('<td class="pm-details-side pm-details-cut"><span title="2h 51m" data-title-value>2h 51m</span></td>', $body, $where);
            self::assertStringContainsString('<a class="btn btn--xs btn--quiet btn--faint pm-site-edit" href="https://www.themoviedb.org/movie/949/edit"', $body, $where);
            self::assertStringContainsString('<button type="button" class="pm-candidate-toggle" aria-expanded="false" aria-label="Details of Heat (1995), TMDB 949"', $body, $where);
        }
    }

    public function testThePageOffersDetailsForThePageAndForEachTitleInReview(): void
    {
        $rows = [self::row(4, 'thetvdb', [self::candidate()]), self::row(5, 'thetvdb', [], state: 'not_found')];

        $body = $this->controller(self::reviewWith(self::pageOf($rows)))->content(new Request('GET', '/partials/metadata-matches', ['view' => 'missing-thetvdb']))->getBody();

        self::assertStringContainsString('data-action-change="review-matches.details"', $body);
        self::assertSame(1, substr_count($body, 'data-action="review-matches.title-details"'), 'Only a title with candidates has Details.');
    }

    public function testDetailsShowEachSignalAndEveryCandidateHasItsFixButton(): void
    {
        $facts = new MatchCandidateFacts('Title 4', 2005, ['Heat'], true, 1320.0, [1 => 6, 2 => 24], 'the-office-us');
        $held = self::row(4, 'thetvdb', [self::candidate($facts)], ids: ['tmdb_id' => '2316'], evidence: new MatchEvidence([1 => 6, 2 => 22], 1320.0, ['en']));
        $bare = self::row(6, 'thetvdb', [self::candidate($facts)]);

        $body = $this->controller(self::reviewWith(self::pageOf([$held, $bare])))->content(new Request('GET', '/partials/metadata-matches'))->getBody();

        self::assertStringContainsString('<td class="pm-details-side pm-details-cut"><span title="2 seasons, 28 episodes" data-title-value>2 seasons, 28 episodes</span></td>', $body);
        self::assertStringContainsString('<td class="pm-details-side pm-details-cut"><span title="2 seasons, 30 episodes" data-title-value>2 seasons, 30 episodes</span></td>', $body);
        self::assertSame(2, substr_count($body, 'class="btn btn--xs btn--quiet btn--faint pm-site-edit" href="https://thetvdb.com/series/949/edit"'), 'TheTVDB edits a series by its ID, so every candidate has its Edit on TVDB.');
        self::assertSame(2, preg_match_all('~<span class="pm-candidate-title"><bdi>[^<]+</bdi></span>\s*<a class="btn btn--xs btn--quiet btn--faint pm-site-edit"[^>]*>.*?Edit on TVDB</a>~s', $body), 'Edit on the provider follows the candidate\'s name.');
        self::assertStringNotContainsString('pm-edit', $body, 'The table after Confirm took the place of the pencil.');
    }

    public function testACandidateStoredWithoutFactsSaysHowToScoreItAgain(): void
    {
        $body = $this->controller(self::reviewWith(self::pageOf([self::row(4, 'thetvdb', [self::candidate()])])))->content(new Request('GET', '/partials/metadata-matches'))->getBody();

        self::assertStringContainsString('What this candidate was scored on was not kept. Search Match with an empty search scores it again.', strip_tags($body));
    }

    public function testRematchThatFindsNothingSaysWhatToTry(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('search')->willReturn(Result::successWithArray([]));

        $body = $this->controller($review)->rematch(new Request('GET', '/partials/title/1/rematch', ['service' => 'themoviedb'], routeParams: ['id' => '1']))->getBody();

        self::assertStringContainsString('Nothing found.', $body);
    }

    public function testRematchTheProviderDidNotAnswerSaysWhyInAnAnswerThePageShows(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('search')->willReturn(Result::runtimeFailure('No answer arrived from TMDB. Search again in a moment.', LogLevel::Notice));

        $response = $this->controller($review)->rematch(new Request('GET', '/partials/title/1/rematch', ['service' => 'themoviedb'], routeParams: ['id' => '1']));

        self::assertSame(200, $response->getStatusCode(), 'The page swaps in no answer that has an error status, so the line would never show.');
        self::assertStringContainsString('No answer arrived from TMDB. Search again in a moment.', $response->getBody());
        self::assertStringContainsString('role="alert"', $response->getBody());
        self::assertStringNotContainsString('Nothing found', $response->getBody());
    }

    public function testThePageListsEachWaitingTitleWithItsActions(): void
    {
        $review = self::reviewWith(self::pageOf([self::row(4, 'themoviedb', [self::candidate()], title: 'The Office')]));

        $body = $this->controller($review)->content(new Request('GET', '/partials/metadata-matches'))->getBody();

        self::assertStringContainsString('The Office (2005)', $body);
        self::assertStringContainsString('1 title', $body);
        self::assertStringContainsString('hx-post="/ui/title/4/not-on-provider"', $body);
        self::assertStringContainsString('hx-post="/ui/title/4/provider-match"', $body);
        self::assertStringContainsString('media-panel-poster--empty', $body, 'A provider with no posters draws an empty frame for its candidates.');
        self::assertStringContainsString('src="/media/4/artwork?type=poster"', $body, 'The title shows its own poster.');
    }

    public function testTheRowHeaderShowsWhatTheFilesSayAndTheIdsTheTitleHolds(): void
    {
        $row = self::row(4, 'themoviedb', [self::candidate()], ids: ['tvdb_id' => '73244', 'imdb_id' => 'tt0386676'], evidence: new MatchEvidence([1 => 6, 2 => 22], 1320.0, ['en', 'es']), otherNames: ['The Office US', 'Office']);

        $body = $this->controller(self::reviewWith(self::pageOf([$row])))->content(new Request('GET', '/partials/metadata-matches'))->getBody();

        self::assertStringContainsString('<span>22m</span>', $body);
        self::assertStringContainsString('<span>EN, ES</span>', $body);
        self::assertStringContainsString('<span>2 seasons, 28 episodes</span>', $body);
        self::assertStringContainsString('<a class="pm-link" href="https://thetvdb.com/dereferrer/series/73244" target="_blank" rel="noreferrer noopener" aria-label="Open TheTVDB 73244" data-tooltip="Opens TheTVDB 73244 in a new tab">TheTVDB</a> 73244', $body);
        self::assertStringContainsString('>IMDb</a> tt0386676', $body);
        self::assertStringContainsString('Also known as “The Office US”, “Office”', $body);
    }

    public function testACandidateLinkNamesItsProvider(): void
    {
        $body = $this->controller(self::reviewWith(self::pageOf([self::row(4, 'themoviedb', [self::candidate()])])))->content(new Request('GET', '/partials/metadata-matches'))->getBody();

        self::assertStringContainsString('<a class="pm-link" href="https://www.themoviedb.org/tv/949" target="_blank" rel="noreferrer noopener" aria-label="Open TMDB 949" data-tooltip="Opens TMDB 949 in a new tab">TMDB</a> 949', $body);
        self::assertStringNotContainsString('>ID 949<', $body);
    }

    /**
     * The view names itself with its count over the rows, because the Matches list holds the
     * views, and the kind of title sits on the left of the toolbar before Details.
     */
    public function testTheViewNamesItselfWithItsCountAndOffersTheKindsBeforeDetails(): void
    {
        $body = $this->controller(self::reviewWith(self::pageOf([self::row(4, 'themoviedb', [])], label: 'No Match')))->content(new Request('GET', '/partials/metadata-matches', ['type' => 'series']))->getBody();

        self::assertMatchesRegularExpression('~<h2 class="pm-view-name"><i class="[^"]*fa-user-check[^"]*pm-view-icon"[^>]*></i> No Match <span class="pm-view-count" id="review-matches-total">1</span></h2>~', $body, 'No Match names itself with a person with a check mark, because a person decides its titles.');
        self::assertStringNotContainsString('tabs__count', $body, 'The views are the Matches list\'s, never tabs over the rows.');
        self::assertMatchesRegularExpression('~aria-pressed="true"\s+hx-get="/partials/metadata-matches\?view=notfound&amp;type=series"[^>]*>Series</button>~', $body);
        self::assertStringContainsString('hx-get="/partials/metadata-matches?view=notfound"', $body, 'All is the default, so its address carries no type.');
        self::assertLessThan(strpos($body, 'data-action-change="review-matches.details"'), strpos($body, 'aria-label="Kind of title"'), 'The kind of title comes before Details.');
        self::assertStringContainsString('<div class="segmented-control" id="review-matches-kinds" role="group" aria-label="Kind of title">', $body, 'The kinds carry an id, so the refresh after a decision swaps their counts with the view\'s.');
    }

    public function testTheListPutsThePageAddressInTheAddressBar(): void
    {
        $response = $this->controller(self::reviewWith(self::pageOf([self::row(4, 'thetvdb', [])], 60)))->content(new Request('GET', '/partials/metadata-matches', ['view' => 'missing-thetvdb', 'page' => '2', 'page_size' => '50']));

        self::assertSame('/metadata-matches/titles?view=missing-thetvdb&page_size=50', $response->getHeaders()['HX-Push-Url'] ?? null, 'The service answered page 1, so the address says so.');
    }

    public function testTheCountsFollowTheTopBarAfterADecisionWithoutMovingTheRows(): void
    {
        $body = $this->controller(self::reviewWith(self::pageOf([self::row(4, 'thetvdb', [])], 45)))->content(new Request('GET', '/partials/metadata-matches', ['view' => 'missing-thetvdb', 'page_size' => '10']))->getBody();

        self::assertSame(1, preg_match('~<div class="pm-view-head" id="review-matches-head"[^>]*>~', $body, $island));
        $tag = $island[0] ?? '';
        self::assertStringContainsString('hx-trigger="' . AppDestination::ReviewMatches->countEvents() . ', ' . TopbarPagesNotifier::TRIGGER . '"', $tag, 'The count refreshes on every event the top bar count does, and on a switch saved in another tab, as the top bar does.');
        self::assertStringContainsString('hx-get="/partials/metadata-matches/refresh?view=missing-thetvdb&amp;page_size=10"', $tag);
        self::assertStringContainsString('hx-select="#review-matches-head" hx-select-oob="#review-matches-found,#review-matches-groups,#review-matches-kinds,#review-matches-pager"', $tag, 'Only the heading with its count and line, the line of what a search finds, the groups, the kinds of title with their counts, and the pager are taken, never the rows.');
        self::assertStringContainsString('<p class="pm-view-sub" id="review-matches-view-sub">', $body);
        self::assertStringContainsString('hx-disinherit="*"', $tag, 'The links inside keep their own behavior.');
        self::assertStringContainsString('<span class="pm-view-count" id="review-matches-total">45</span>', $body);
        self::assertStringContainsString('<div id="review-matches-pager">', $body);
    }

    public function testTheRefreshKeepsTheAddressBarAndAnEmptyViewKeepsItsTotalToSwap(): void
    {
        $response = $this->controller(self::reviewWith(self::pageOf([])))->refresh(new Request('GET', '/partials/metadata-matches/refresh', ['view' => 'hidden']));

        self::assertArrayNotHasKey('HX-Push-Url', $response->getHeaders());
        self::assertStringContainsString('<span class="pm-view-count" id="review-matches-total">0</span>', $response->getBody(), 'A view emptied by the last decision still answers its count, so the old one is replaced.');
        self::assertStringContainsString('<div id="review-matches-pager"></div>', $response->getBody());
    }

    public function testAnUnknownViewReadsAsNoMatch(): void
    {
        $response = $this->controller(self::reviewWith(self::pageOf([])))->content(new Request('GET', '/partials/metadata-matches', ['view' => 'missing-plex', 'type' => 'album', 'page_size' => '7']));

        self::assertSame('/metadata-matches/titles?view=notfound', $response->getHeaders()['HX-Push-Url'] ?? null);
    }

    public function testAMissingViewShowsEachTitleStateAndItsAction(): void
    {
        $rows = [
            self::row(4, 'thetvdb', [], 'not_found'),
            self::row(5, 'thetvdb', [], 'not_on_provider'),
            self::row(6, 'thetvdb', [self::candidate()], 'review'),
            self::row(7, 'thetvdb', [], 'none'),
        ];

        $body = $this->controller(self::reviewWith(self::pageOf($rows)))->content(new Request('GET', '/partials/metadata-matches', ['view' => 'missing-thetvdb']))->getBody();

        self::assertStringContainsString('>No Candidates<', $body);
        self::assertStringContainsString('>Not on TheTVDB<', $body);
        self::assertStringContainsString('>With Candidates<', $body);
        self::assertStringNotContainsString('Needs Review', $body);
        self::assertStringContainsString('>Not Searched<', $body);
        self::assertStringContainsString('hx-post="/ui/title/5/provider-match/clear"', $body, 'A decided title offers Clear Decision.');
        self::assertStringNotContainsString('hx-post="/ui/title/5/not-on-provider"', $body);
        self::assertStringContainsString('hx-post="/ui/title/4/not-on-provider"', $body);
        self::assertSame(1, substr_count($body, 'class="pm-candidates"'), 'Only the title in review lists candidates.');
        self::assertSame(4, substr_count($body, 'class="pm-rematch"'), 'Every title can be searched again.');
    }

    public function testATitleWithoutADecisionIsLabeledAsNeedingAMatchOverItsPossibleMatches(): void
    {
        $rows = [
            self::row(4, 'thetvdb', [self::candidate()], 'review'),
            self::row(5, 'thetvdb', [], 'not_on_provider'),
            self::row(6, 'thetvdb', [], 'not_found'),
        ];

        $body = $this->controller(self::reviewWith(self::pageOf($rows)))->content(new Request('GET', '/partials/metadata-matches', ['view' => 'missing-thetvdb']))->getBody();

        self::assertSame(2, preg_match_all('~<p class="pm-row-bar">(?:<i [^>]*></i> )?Needs a match</p>~', $body), 'A decided title needs no match.');
        self::assertSame(1, substr_count($body, '<p class="pm-row-bar">Not on TheTVDB</p>'), 'The bar of a decided title says the decision.');
        self::assertSame(1, substr_count($body, '<h3 class="pm-label">Possible Matches</h3>'), 'Only the title in review lists candidates.');
        self::assertMatchesRegularExpression('~<h3 class="pm-label">Possible Matches</h3>\s*<ol class="pm-candidates"~', $body);
    }

    public function testEveryRowOffersHideOutsideHiddenAndUnhideOnHidden(): void
    {
        $rows = [self::row(4, 'thetvdb', [], 'not_found'), self::row(5, 'themoviedb', [self::candidate()])];

        $missing = $this->controller(self::reviewWith(self::pageOf($rows)))->content(new Request('GET', '/partials/metadata-matches', ['view' => 'missing-thetvdb']))->getBody();
        $review = $this->controller(self::reviewWith(self::pageOf($rows)))->content(new Request('GET', '/partials/metadata-matches'))->getBody();
        $hidden = $this->controller(self::reviewWith(self::pageOf($rows)))->content(new Request('GET', '/partials/metadata-matches', ['view' => 'hidden']))->getBody();

        foreach ([$missing, $review] as $body) {
            self::assertStringContainsString('hx-post="/ui/title/4/provider-match/hide"', $body);
            self::assertStringContainsString('hx-post="/ui/title/5/provider-match/hide"', $body);
            self::assertStringNotContainsString('/unhide"', $body);
        }
        self::assertStringContainsString('hx-post="/ui/title/4/provider-match/unhide"', $hidden);
        self::assertStringNotContainsString('/provider-match/hide"', $hidden);
        self::assertStringContainsString('>No Candidates<', $hidden, 'A hidden title says why it still has no match.');
        self::assertStringContainsString('Each title listed here is one you hid', $hidden);
    }

    public function testTheHiddenViewKeepsItsAddress(): void
    {
        $response = $this->controller(self::reviewWith(self::pageOf([])))->content(new Request('GET', '/partials/metadata-matches', ['view' => 'hidden', 'type' => 'movie']));

        self::assertSame('/metadata-matches/titles?view=hidden&type=movie', $response->getHeaders()['HX-Push-Url'] ?? null);
        self::assertStringContainsString('No titles are hidden.', $response->getBody());
    }

    /**
     * Clear Decision on Set by You takes the title off the view, so its answer swaps nothing and
     * draws the page again in place, while Clear Decision on another view answers in its row.
     */
    public function testClearDecisionOnYourMatchesDrawsThePageAgainInPlace(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('clear')->willReturn(Result::successWithString('Decision cleared.', '', LogLevel::Debug));

        $refilled = $this->controller($review)->clear($this->post(['service' => 'thetvdb', 'from' => 'review', 'refill' => '1']));
        $inRow = $this->controller($review)->clear($this->post(['service' => 'thetvdb', 'from' => 'review']));

        self::assertSame('', $refilled->getBody());
        self::assertSame(ProviderMatchController::CHANGED_EVENT . ', ' . ProviderMatchesNotifier::REFILL_EVENT, $refilled->getHeaders()['HX-Trigger'] ?? null);
        self::assertSame('none', $refilled->getHeaders()['HX-Reswap'] ?? null);
        self::assertStringContainsString('Decision cleared.', $inRow->getBody());
        self::assertArrayNotHasKey('HX-Reswap', $inRow->getHeaders());
    }

    /**
     * Hide and Unhide on a view of Metadata Matches take the title off the page, so their answer
     * swaps nothing and asks the tab to draw the same page again in place, where the later rows
     * move up, and tells every open page so the counts follow. A Hide that failed answers with its
     * line in the row and leaves the page as it is.
     */
    public function testHideAndUnhideDrawThePageAgainInPlaceAndAFailureAnswersWithItsLine(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('setHidden')->willReturnCallback(static fn(int $titleId, string $service, bool $hidden): Result => Result::successWithString(
            ($hidden ? 'Hidden ' : 'Unhidden ') . $titleId . ' ' . $service,
            '',
            LogLevel::Debug,
        ));
        $failing = self::createStub(ProviderMatchReview::class);
        $failing->method('setHidden')->willReturn(Result::databaseFailure('The title could not be hidden.'));

        $hid = $this->controller($review)->hide($this->post(['service' => 'thetvdb', 'from' => 'review']));
        $shown = $this->controller($review)->unhide($this->post(['service' => 'thetvdb', 'from' => 'review']));
        $failed = $this->controller($failing)->hide($this->post(['service' => 'thetvdb', 'from' => 'review']));

        foreach ([$hid, $shown] as $answer) {
            self::assertSame('', $answer->getBody());
            self::assertSame(ProviderMatchController::CHANGED_EVENT . ', ' . ProviderMatchesNotifier::REFILL_EVENT, $answer->getHeaders()['HX-Trigger'] ?? null);
            self::assertSame('none', $answer->getHeaders()['HX-Reswap'] ?? null);
        }
        self::assertStringContainsString('inline-status--error', $failed->getBody());
        self::assertArrayNotHasKey('HX-Reswap', $failed->getHeaders());
    }

    public function testOnlyAMissingViewOffersSearchMissingForItsProvider(): void
    {
        $missing = $this->viewBody('missing-thetvdb');

        self::assertSame(1, substr_count($missing, 'hx-post="/ui/metadata-matches/search-missing"'));
        self::assertStringContainsString('hx-vals="{&quot;service&quot;:&quot;thetvdb&quot;}"', $missing);
        self::assertStringContainsString('data-tooltip="Fetches what TheTVDB lacks, and searches TheTVDB by name for titles with no TheTVDB ID from any source"', $missing);
        self::assertStringContainsString('Search Missing', $missing);
        self::assertStringNotContainsString('/ui/metadata-matches/search-missing', $this->viewBody('review'));
        self::assertStringNotContainsString('/ui/metadata-matches/search-missing', $this->viewBody('hidden'));
    }

    private function viewBody(string $view): string
    {
        $rows = [self::row(4, 'thetvdb', [], 'not_found')];

        return $this->controller(self::reviewWith(self::pageOf($rows)))->content(new Request('GET', '/partials/metadata-matches', ['view' => $view]))->getBody();
    }

    public function testSearchMissingAnswersWithItsButtonAndWhatItQueued(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('searchMissing')->willReturnCallback(static fn(string $service): Result => $service === 'themoviedb'
            ? Result::successWithString('Queued a search for what TMDB is missing. The counts follow when it ends.', '', LogLevel::Debug)
            : Result::invalidArgumentFailure('No usable connection of that provider.'));
        $press = fn(string $service): string => $this->controller($review)
            ->searchMissing(new Request('POST', '/ui/metadata-matches/search-missing', [], [], ['service' => $service]))->getBody();

        $queued = $press('themoviedb');
        $refused = $press('plex');

        self::assertStringContainsString('id="review-matches-search"', $queued);
        self::assertStringContainsString('Queued a search for what TMDB is missing.', $queued);
        self::assertStringContainsString('hx-post="/ui/metadata-matches/search-missing"', $queued, 'The button stays for another press.');
        self::assertStringNotContainsString('inline-status--error', $queued);
        self::assertStringContainsString('No usable connection of that provider.', $refused);
        self::assertStringContainsString('inline-status--error', $refused);
    }

    public function testAnEmptyMissingViewSaysEveryTitleHasAMatch(): void
    {
        $body = $this->controller(self::reviewWith(self::pageOf([])))->content(new Request('GET', '/partials/metadata-matches', ['view' => 'missing-thetvdb']))->getBody();

        self::assertStringContainsString('No title is missing from this provider.', $body);
    }

    public function testThePagerOffersPageSizesAndKeepsTheView(): void
    {
        $body = $this->controller(self::reviewWith(self::pageOf([self::row(4, 'thetvdb', [])], 45)))->content(new Request('GET', '/partials/metadata-matches', ['view' => 'missing-thetvdb', 'type' => 'movie']))->getBody();

        self::assertStringContainsString('Titles Per Page', $body);
        self::assertStringContainsString('&quot;name&quot;:&quot;page_size&quot;', $body);
        self::assertStringContainsString('&quot;value&quot;:&quot;100&quot;', $body);
        self::assertStringContainsString('hx-get="/partials/metadata-matches?view=missing-thetvdb&amp;type=movie&amp;page=2"', $body);
        self::assertStringContainsString('hx-include="#review-matches-page-size input[name=&#039;page_size&#039;]"', $body);
    }

    public function testThePageCarriesOneTheTvdbLineWhileItListsTheTvdbCandidates(): void
    {
        $review = self::reviewWith(self::pageOf([self::row(4, 'thetvdb', [self::candidate(), self::candidate()]), self::row(5, 'thetvdb', [self::candidate()]), self::row(6, 'themoviedb', [self::candidate()])]));

        $body = $this->controller($review)->content(new Request('GET', '/partials/metadata-matches'))->getBody();

        self::assertSame(1, substr_count($body, 'Candidates from'), 'One line for the page, never one per candidate or row.');
        self::assertMatchesRegularExpression('~<p class="pm-credit" data-candidates-credit="thetvdb">\s*<span class="provider-credit">Candidates from <a class="provider-credit-link" href="https://thetvdb.com"~', $body);
        self::assertSame(2, substr_count($body, 'data-candidates-from="thetvdb"'));
    }

    public function testThePageHidesTheTheTvdbLineWhileItListsNoTheTvdbCandidates(): void
    {
        $review = self::reviewWith(self::pageOf([self::row(4, 'thetvdb', []), self::row(6, 'themoviedb', [self::candidate()])]));

        $body = $this->controller($review)->content(new Request('GET', '/partials/metadata-matches'))->getBody();

        self::assertStringContainsString('<p class="pm-credit" data-candidates-credit="thetvdb" hidden>', $body, 'Search Match can still list them, so the line waits hidden.');
        self::assertStringNotContainsString('data-candidates-from="thetvdb"', $body);
    }

    public function testTheMatchBlockCarriesOneTheTvdbLineWhileItListsTheTvdbCandidates(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('states')->willReturn(Result::successWithArray([
            ['service' => 'thetvdb', 'label' => 'TheTVDB', 'candidates' => [self::candidate(), self::candidate()]] + self::state('review', false),
            self::state('review', false),
        ]));
        $review->method('details')->willReturn(Result::runtimeFailure('The Details could not be read.', LogLevel::Debug));

        $body = $this->controller($review)->block(new Request('GET', '/partials/title/1/provider-match', routeParams: ['id' => '1']))->getBody();

        self::assertStringContainsString('class="pm-block" data-match-target data-candidates-scope', $body);
        self::assertSame(1, substr_count($body, 'Candidates from'));
        self::assertStringContainsString('<p class="pm-credit" data-candidates-credit="thetvdb">', $body);
    }

    /** The match box of a title's dialog offers the title's other names under each Search Match, as Metadata Matches does. */
    public function testTheMatchBlockOffersTheTitlesOtherNamesToSearchFor(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('states')->willReturn(Result::successWithArray([self::state('review', false)]));
        $review->method('otherNames')->willReturn(['La Chaleur']);

        $block = $this->controller($review)->block(new Request('GET', '/partials/title/1/provider-match', routeParams: ['id' => '1']))->getBody();
        $dialog = $this->controller($review)->dialog(new Request('GET', '/partials/ctx-dialog/metadata-matches', ['title_id' => '1']))->getBody();

        foreach (['block' => $block, 'dialog' => $dialog] as $where => $body) {
            self::assertMatchesRegularExpression('~<p class="pm-try"><span class="pm-try-lead">Try searching for:</span> <button type="button" class="pm-try-name" data-action="provider-match.try-name" data-try-field="pm-rematch-detail-1-[a-z]+"><bdi>La Chaleur</bdi></button></p>~', $body, $where);
        }
    }

    public function testThePageWithNothingWaitingSaysSo(): void
    {
        $review = self::reviewWith(self::pageOf([]));

        $body = $this->controller($review)->content(new Request('GET', '/partials/metadata-matches'))->getBody();

        self::assertStringContainsString('No titles are waiting to be matched.', $body, 'The stub says matching is off.');
    }

    public function testThePosterIsServedFromThisOrigin(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('poster')->willReturnCallback(static fn(string $service, string $path): ?CoverImage => $path === '/heat.jpg' ? new CoverImage('jpeg', 'image/jpeg') : null);

        $served = $this->controller($review)->poster(new Request('GET', '/ui/provider-match/poster', ['service' => 'themoviedb', 'path' => '/heat.jpg']));
        $missing = $this->controller($review)->poster(new Request('GET', '/ui/provider-match/poster', ['service' => 'themoviedb', 'path' => '/none.jpg']));

        self::assertSame([200, 'jpeg', 'image/jpeg'], [$served->getStatusCode(), $served->getBody(), $served->getHeaders()['Content-Type'] ?? '']);
        self::assertSame(404, $missing->getStatusCode());
    }

    /** @param array<string, string> $body */
    private function post(array $body): Request
    {
        return new Request('POST', '/ui/title/1/provider-match', [], [], $body, ['id' => '1']);
    }

    /** Moved draws each pair with both folders, what the kept title holds, and its two actions. */
    public function testMovedTitlesShowsEachPairWithItsTwoActions(): void
    {
        $pair = new MediaTitleMovePair(7, 2, 4, MediaKind::Series, 'Lab Show', 2020, '/media/Series/ANIME/Lab Show (2020)', '/media/Series/ANIME-DUB/Lab Show (2020)', 4, 4, ['Keep'], ['sonarr'], '2026-11-22 10:00:00');
        $page = ['rows' => [], 'pairs' => [new MovedTitleRow($pair, '')], 'total' => 1, 'page' => 1, 'pages' => 1, 'label' => 'Moved'];

        $body = $this->controller(self::reviewWith($page))->content(new Request('GET', '/partials/metadata-matches', ['view' => 'moved']))->getBody();

        self::assertStringContainsString('Lab Show (2020)</h2>', $body);
        self::assertStringContainsString('/media/Series/ANIME/Lab Show (2020)', $body);
        self::assertStringContainsString('Now at <span data-tooltip="The folder that holds the files now">/<bdi>media</bdi>/<bdi>Series</bdi>/<bdi>ANIME-DUB</bdi>/<bdi>Lab Show (2020)</bdi></span>', $body);
        self::assertStringContainsString('<span>4 files missing</span>', $body);
        self::assertStringContainsString('<span>Tag Keep</span>', $body);
        self::assertStringContainsString('<span>Sonarr</span>', $body);
        self::assertStringContainsString('hx-post="/ui/moved-titles/7/keep-one"', $body);
        self::assertStringContainsString('hx-post="/ui/moved-titles/7/keep-both"', $body);
        self::assertStringContainsString('the 4 files there join it. The second title is removed.', $body);
    }

    /** Each action on a pair replaces its row with what it did and raises the event the top bar follows. */
    /**
     * Each decision tells every open page through Mercure, so the top bar's count, the overview,
     * and a view open in another tab follow it as the tab that decided does. A decision that
     * failed tells them too, as its own tab refreshes, because what failed may be a later step.
     */
    public function testEachDecisionTellsEveryOpenPage(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('setHidden')->willReturn(Result::successWithString('Hidden.', '', LogLevel::Debug));
        $review->method('confirm')->willReturn(Result::successWithString('Confirmed.', '', LogLevel::Debug));
        $review->method('differences')->willReturn(Result::successWithObject(new ConfirmedMatchDifferences('themoviedb', 'TMDB', [])));
        $review->method('markNotOnProvider')->willReturn(Result::invalidArgumentFailure('This title is gone.'));
        $moved = self::createStub(MovedTitleReview::class);
        $moved->method('keepOne')->willReturn(Result::successWithString('Kept as one title.', '', LogLevel::Debug));
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::exactly(4))
            ->method('publishEvent')
            ->with(MercureTopics::tasks(), self::isInstanceOf(ProviderMatchesChangedEvent::class))
            ->willReturn(Result::success());
        $controller = $this->controller($review, $moved, notifier: new ProviderMatchesNotifier($publisher, new ResultHandler(self::createStub(LoggerInterface::class))));

        $controller->hide($this->post(['service' => 'thetvdb', 'from' => 'review']));
        $controller->confirm($this->post(['service' => 'themoviedb', 'provider_id' => '949', 'from' => 'review']));
        $controller->notOnProvider($this->post(['service' => 'themoviedb', 'from' => 'review']));
        $controller->keepOne(new Request('POST', '/ui/moved-titles/7/keep-one', body: ['from' => 'review'], routeParams: ['id' => '7']));
    }

    /**
     * A decision that took a title off its view names the title in the event every open page
     * hears, so a second tab takes that title's card away rather than keep it while its count
     * reads 0. A decision that failed took nothing off, so it names no title.
     */
    public function testADecisionNamesTheTitleItTookOffEveryPage(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('confirm')->willReturn(Result::successWithString('Confirmed.', '', LogLevel::Debug));
        $review->method('differences')->willReturn(Result::successWithObject(new ConfirmedMatchDifferences('themoviedb', 'TMDB', [])));
        $review->method('markNotOnProvider')->willReturn(Result::invalidArgumentFailure('This title is gone.'));
        $titles = [];
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(static function (string $topic, ProviderMatchesChangedEvent $event) use (&$titles): Result {
            $titles[] = $event->toArray()['title_ids'];

            return Result::success();
        });
        $controller = $this->controller($review, notifier: new ProviderMatchesNotifier($publisher, new ResultHandler(self::createStub(LoggerInterface::class))));

        $controller->confirm($this->post(['service' => 'themoviedb', 'provider_id' => '949', 'from' => 'review']));
        $controller->notOnProvider($this->post(['service' => 'themoviedb', 'from' => 'review']));

        self::assertSame([[1], []], $titles);
    }

    public function testAnActionOnAPairReplacesItsRow(): void
    {
        $moved = self::createStub(MovedTitleReview::class);
        $moved->method('keepOne')->willReturn(Result::successWithString('Kept as one title at /media/Series/ANIME-DUB/Lab Show (2020).', '', LogLevel::Debug));
        $moved->method('keepBoth')->willReturn(Result::invalidArgumentFailure('This pair is no longer offered. Reload the page.'));
        $request = new Request('POST', '/ui/moved-titles/7/keep-one', body: ['from' => 'review'], routeParams: ['id' => '7']);

        $kept = $this->controller(self::createStub(ProviderMatchReview::class), $moved)->keepOne($request);
        $both = $this->controller(self::createStub(ProviderMatchReview::class), $moved)->keepBoth($request);

        self::assertSame(ProviderMatchController::CHANGED_EVENT, $kept->getHeaders()['HX-Trigger'] ?? null);
        self::assertStringContainsString('Kept as one title at /media/Series/ANIME-DUB/Lab Show (2020).', $kept->getBody());
        self::assertStringContainsString('inline-status--success', $kept->getBody());
        self::assertStringContainsString('This pair is no longer offered.', $both->getBody());
        self::assertStringContainsString('inline-status--error', $both->getBody());
    }

    /** The Metadata Matches overview's address draws the overview, and an older address that names a view opens that view in its area. */
    public function testAnOldAddressOfAViewOpensItsArea(): void
    {
        $controller = $this->controller(self::reviewWith(self::pageOf([])));

        $orders = $controller->page(new Request('GET', '/metadata-matches', ['view' => 'orders', 'group' => 'switch']));
        $wrong = $controller->page(new Request('GET', '/metadata-matches', ['view' => 'wrong']));

        self::assertSame([302, '/metadata-matches/episodes?view=orders&group=switch'], [$orders->getStatusCode(), $orders->getHeaders()['Location'] ?? '']);
        self::assertSame('/metadata-matches/servers?view=wrong&group=switch', $wrong->getHeaders()['Location'] ?? '', 'Media Server: No Match opens on Wrong Order.');
    }

    /**
     * An address that names a view that is not there opens No Match in Title Matching, whichever area or
     * old address names it, and keeps the name in the address so the page says which view it was
     * and why it is not there.
     */
    public function testAnAddressOfAViewThatIsNotThereOpensToDecideAndSaysSo(): void
    {
        $line = 'The address names a view that Metadata Matches does not have, so No Match is shown in its place.';
        $controller = $this->controller(self::reviewWith(self::pageOf([], 0, 'No Match') + ['absent' => $line]));

        $old = $controller->page(new Request('GET', '/metadata-matches', ['view' => 'nothing']));
        $episodes = $controller->area(new Request('GET', '/metadata-matches/episodes', ['view' => 'missing-plex', 'q' => 'star'], routeParams: ['area' => 'episodes']));
        $titles = $controller->area(new Request('GET', '/metadata-matches/titles', ['view' => 'nothing'], routeParams: ['area' => 'titles']));

        self::assertSame([302, '/metadata-matches/titles?view=nothing'], [$old->getStatusCode(), $old->getHeaders()['Location'] ?? '']);
        self::assertSame([302, '/metadata-matches/titles?view=missing-plex&q=star'], [$episodes->getStatusCode(), $episodes->getHeaders()['Location'] ?? '']);
        self::assertSame(200, $titles->getStatusCode());
        self::assertStringContainsString('id="review-matches-absent"', $titles->getBody());
        self::assertStringContainsString($line, $titles->getBody());
    }

    /** An area's address that names a view of another area opens that view where it belongs, and an unknown area is not found. */
    public function testAnAreaOpensOnlyItsOwnViews(): void
    {
        $controller = $this->controller(self::reviewWith(self::pageOf([])), overview: self::overviewOf(new MatchesFigures(toDecide: 3)));

        $moved = $controller->area(new Request('GET', '/metadata-matches/servers', ['view' => 'moved'], routeParams: ['area' => 'servers']));
        $unknown = $controller->area(new Request('GET', '/metadata-matches/nowhere', routeParams: ['area' => 'nowhere']));

        self::assertSame('/metadata-matches/titles?view=moved', $moved->getHeaders()['Location'] ?? '');
        self::assertSame(404, $unknown->getStatusCode());
    }

    /**
     * Media Server: No Match narrowed to one series opens on the half that lists the series, so an
     * address that names the other half is sent on to it, and the page never lists a series under
     * the name and the count of the half it is not in.
     */
    public function testMediaServerNoMatchNarrowedToOneSeriesOpensOnTheHalfThatListsIt(): void
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('page')->willReturn(Result::successWithArray(['rows' => [], 'pairs' => [], 'orders' => [], 'changes' => [], 'wrong' => [], 'groups' => ['switch' => 0, 'needs' => 1], 'series' => 'Some Show (2024)', 'total' => 1, 'page' => 1, 'pages' => 1, 'label' => 'No Match']));
        $review->method('missingProviders')->willReturn(['themoviedb', 'thetvdb']);
        $review->method('serverHalfOf')->willReturnCallback(static fn(int $titleId): string => $titleId === 7 ? 'needs' : 'switch');
        $controller = $this->controller($review);

        $asked = $controller->area(new Request('GET', '/metadata-matches/servers', ['view' => 'wrong', 'group' => 'switch', 'title' => '7'], routeParams: ['area' => 'servers']));
        $own = $controller->area(new Request('GET', '/metadata-matches/servers', ['view' => 'wrong', 'group' => 'needs', 'title' => '7'], routeParams: ['area' => 'servers']));
        $other = $controller->area(new Request('GET', '/metadata-matches/servers', ['view' => 'wrong', 'group' => 'switch', 'title' => '8'], routeParams: ['area' => 'servers']));
        $partial = $controller->content(new Request('GET', '/partials/metadata-matches', ['view' => 'wrong', 'title' => '7', 'group' => 'switch']));
        $whole = $controller->content(new Request('GET', '/partials/metadata-matches', ['view' => 'wrong', 'group' => 'needs']));

        self::assertSame([302, '/metadata-matches/servers?view=wrong&group=needs&title=7'], [$asked->getStatusCode(), $asked->getHeaders()['Location'] ?? '']);
        self::assertSame(200, $own->getStatusCode());
        self::assertSame(200, $other->getStatusCode(), 'A series under Wrong Order stays there.');
        self::assertSame('/metadata-matches/servers?view=wrong&group=needs&title=7', $partial->getHeaders()['HX-Push-Url'] ?? '');
        self::assertSame('/metadata-matches/servers?view=wrong&group=needs', $whole->getHeaders()['HX-Push-Url'] ?? '', 'A half of every series is the half the address names.');
    }

    /** The bare address of Compare Providers keeps the side it names. */
    public function testTheBareAddressOfCompareProvidersKeepsItsSide(): void
    {
        $compare = self::createStub(CompareProviders::class);
        $seen = [];
        $compare->method('page')->willReturnCallback(static function (ReviewMatchesQuery $query) use (&$seen): Result {
            $seen[] = $query->side->value;

            return Result::successWithArray(['titles' => [], 'records' => [], 'seasons' => [], 'names' => ['other' => 0, 'none' => 0], 'undecided' => 0, 'ranked' => false, 'total' => 0, 'whole' => 0, 'page' => 1, 'pages' => 1, 'available' => true]);
        });
        $controller = $this->controller(self::reviewWith(self::pageOf([])), compare: $compare);

        $controller->area(new Request('GET', '/metadata-matches/compare', ['has' => 'tmdb'], routeParams: ['area' => 'compare']));
        $controller->area(new Request('GET', '/metadata-matches/compare', routeParams: ['area' => 'compare']));

        self::assertSame(['tmdb', 'tvdb'], $seen);
    }

    /** The overview's cards draw the Suggested box over the first area that waits, and each card's count and button. */
    public function testTheOverviewCardsSuggestTheFirstAreaThatWaits(): void
    {
        $body = $this->controller(self::reviewWith(self::pageOf([])), overview: self::overviewOf(new MatchesFigures(toDecide: 3, serverGroups: ['switch' => 2], wrongFiles: 5, servers: [['name' => 'Plex', 'shown' => 100, 'wrong' => 5]])))
            ->menu(new Request('GET', '/partials/metadata-matches/menu'))->getBody();

        self::assertStringContainsString('Choose a match for the 3&nbsp;titles that Tabularr could not match by itself.', $body);
        self::assertStringContainsString('href="/metadata-matches/titles"', $body);
        self::assertStringContainsString('href="/metadata-matches/servers"', $body);
        self::assertStringContainsString('Plex shows 5 files wrong.', $body);
    }

    /**
     * The Matches list draws each area as a group of its own, its heading first, so the space
     * between the groups parts them, and Overview and Hidden stay outside every group.
     */
    public function testTheMatchesListDrawsEachAreaAsAGroupOfItsOwn(): void
    {
        $body = $this->controller(self::reviewWith(self::pageOf([])), overview: self::overviewOf(new MatchesFigures(toDecide: 3)))
            ->menu(new Request('GET', '/partials/metadata-matches/menu'))->getBody();

        self::assertSame(4, preg_match_all('~<div class="pm-nav__group">\s*<div class="pm-nav__heading">[^<]+</div>~', $body), 'Titles, Episodes, Media Server Matching, and Compare Providers.');
        self::assertSame(0, preg_match('~<div class="pm-nav__group">\s*<a[^>]*><span class="pm-nav__label">Overview~', $body));
    }

    /**
     * The overview says what its steps check in words that fit movies and series alike, and
     * names who Compare Providers is for as users.
     */
    public function testTheOverviewSaysWhatItChecksForMoviesAndSeriesAlike(): void
    {
        $page = $this->controller(self::reviewWith(self::pageOf([])), overview: self::overviewOf(new MatchesFigures(toDecide: 3)))->page(new Request('GET', '/metadata-matches'))->getBody();

        self::assertStringContainsString('<p class="pm-purpose">These steps check that each movie and series has its right match, and that each episode plays as the right one.</p>', $page);
        self::assertStringNotContainsString('each file plays as the right episode', $page);
        self::assertStringContainsString('This is for users who add data to TMDB or TVDB.', $page);
        self::assertStringNotContainsString('for people who', $page);
    }

    /**
     * On the overview, the Matches list's refresh brings the cards along, so one request counts
     * for both, and the cards fetch nothing by themselves. On an area the answer holds no cards.
     */
    public function testOnTheOverviewTheMenuRefreshBringsTheCardsAlong(): void
    {
        $figures = new MatchesFigures(toDecide: 3);
        $page = $this->controller(self::reviewWith(self::pageOf([])), overview: self::overviewOf($figures))->page(new Request('GET', '/metadata-matches'))->getBody();
        $refresh = $this->controller(self::reviewWith(self::pageOf([])), overview: self::overviewOf($figures))
            ->menu(new Request('GET', '/partials/metadata-matches/menu'))->getBody();
        $onArea = $this->controller(self::reviewWith(self::pageOf([])), overview: self::overviewOf($figures))
            ->menu(new Request('GET', '/partials/metadata-matches/menu', ['view' => 'notfound']))->getBody();

        self::assertMatchesRegularExpression('/<div id="matches-menu"[^>]*hx-select-oob="#matches-tabs,#matches-overview"/s', $page);
        self::assertSame(1, preg_match('/<div id="matches-overview"[^>]*>/', $page, $cards));
        self::assertStringNotContainsString('hx-get', $cards[0] ?? '', 'The cards send no request of their own.');
        self::assertMatchesRegularExpression('/<div id="matches-overview".*Choose a match for the 3&nbsp;titles that Tabularr could not match by itself\./s', $refresh);
        self::assertStringNotContainsString('id="matches-overview"', $onArea);
        self::assertStringNotContainsString('#matches-overview', $onArea);
    }

    /**
     * The Matches list's refresh after a decision brings the area's Suggested line along with its
     * new count, and on an area with nothing to suggest it brings the line's empty place, so a
     * line that no longer applies goes away.
     */
    public function testTheMenuRefreshBringsTheAreasSuggestedLineAlong(): void
    {
        $waiting = $this->controller(self::reviewWith(self::pageOf([])), overview: self::overviewOf(new MatchesFigures(toDecide: 3)))
            ->menu(new Request('GET', '/partials/metadata-matches/menu', ['view' => 'moved']))->getBody();
        $settled = $this->controller(self::reviewWith(self::pageOf([])), overview: self::overviewOf(new MatchesFigures()))
            ->menu(new Request('GET', '/partials/metadata-matches/menu', ['view' => 'notfound']))->getBody();
        $overview = $this->controller(self::reviewWith(self::pageOf([])), overview: self::overviewOf(new MatchesFigures(toDecide: 3)))
            ->menu(new Request('GET', '/partials/metadata-matches/menu'))->getBody();

        self::assertStringContainsString('hx-select-oob="#matches-tabs,#review-matches-suggestion"', $waiting);
        self::assertMatchesRegularExpression('/<p[^>]*id="review-matches-suggestion"[^>]*>.*Choose a match for the 3&nbsp;titles that Tabularr could not match by itself\./s', $waiting);
        self::assertMatchesRegularExpression('/<p id="review-matches-suggestion" hidden><\/p>/', $settled);
        self::assertStringNotContainsString('review-matches-suggestion', $overview, 'The overview has no Suggested line of an area to follow.');
    }

    /**
     * The Suggested line shows only where it points to another view, so the view it names, such
     * as Title: No Match when titles wait there, shows no Suggested line of its own on either half, on the page and
     * after the Matches list's refresh, while every other view of the area keeps it. The same
     * holds for Compare Providers, whose line names the view its side opens on.
     */
    /**
     * Media Server Matching's Suggested box opens Media Server: No Match on the half it counts, and
     * both halves are that page, so neither half shows the Suggested line.
     */
    public function testMediaServerMatchingsSuggestedLineOpensItsNoMatchPage(): void
    {
        $figures = new MatchesFigures(serverGroups: ['switch' => 3, 'needs' => 5], wrongFiles: 806, servers: [['name' => 'Emby', 'shown' => 900, 'wrong' => 806]]);
        $menu = fn(string $half): string => $this->controller(self::reviewWith(self::pageOf([])), overview: self::overviewOf($figures))
            ->menu(new Request('GET', '/partials/metadata-matches/menu', $half === '' ? [] : ['view' => 'wrong', 'group' => $half]))->getBody();

        self::assertMatchesRegularExpression(
            '~Set the order that matches every file on the media servers that show the 3&nbsp;series in another order\.</span><a class="btn btn--sm pm-suggestion__go" href="/metadata-matches/servers\?view=wrong&amp;group=switch"[^>]*>Open Media Server: No Match</a>~',
            $menu(''),
            'The overview\'s Suggested box opens the half it counts.',
        );
        foreach (['switch', 'needs'] as $half) {
            self::assertMatchesRegularExpression('/<p id="review-matches-suggestion" hidden><\/p>/', $menu($half), 'Each half of Media Server: No Match is the page the line opens, so it shows no line.');
        }
    }

    public function testTheSuggestedLineIsLeftOutOnTheViewItNames(): void
    {
        $figures = new MatchesFigures(toDecide: 3);
        $named = $this->controller(self::reviewWith(self::pageOf([])), overview: self::overviewOf($figures))
            ->area(new Request('GET', '/metadata-matches/titles', ['view' => 'notfound', 'group' => 'none'], routeParams: ['area' => 'titles']))->getBody();
        $other = $this->controller(self::reviewWith(self::pageOf([]) + ['pairs' => []]), overview: self::overviewOf($figures))
            ->area(new Request('GET', '/metadata-matches/titles', ['view' => 'moved'], routeParams: ['area' => 'titles']))->getBody();
        $refreshed = $this->controller(self::reviewWith(self::pageOf([])), overview: self::overviewOf($figures))
            ->menu(new Request('GET', '/partials/metadata-matches/menu', ['view' => 'notfound', 'group' => 'candidates']))->getBody();

        self::assertMatchesRegularExpression('/<p id="review-matches-suggestion" hidden><\/p>/', $named, 'No Match does not suggest itself on either half.');
        self::assertMatchesRegularExpression('/<p id="review-matches-suggestion" hidden><\/p>/', $refreshed, 'The refresh on No Match brings the empty place.');
        self::assertMatchesRegularExpression('/<p[^>]*id="review-matches-suggestion"[^>]*>.*Choose a match for the 3&nbsp;titles that Tabularr could not match by itself\..*>Open Title: No Match</s', $other, 'Moved points to No Match.');
    }

    /**
     * Hidden lists what a person hid in Title Matching and in Media Server Matching, so it has a
     * heading of its own rather than Title Matching's, says what it lists, and shows no area's
     * Suggested line, on the page and after the Matches list's refresh. Its view heading names the
     * group it lists.
     */
    public function testHiddenHasAHeadingOfItsOwnAndNoSuggestedLine(): void
    {
        $figures = new MatchesFigures(toDecide: 3);
        $files = $this->controller(self::reviewWith(['wrong' => [], 'series' => '', 'groups' => ['titles' => 0, 'files' => 2]] + self::pageOf([], 0, 'Hidden')), overview: self::overviewOf($figures))
            ->area(new Request('GET', '/metadata-matches/titles', ['view' => 'hidden', 'group' => 'files'], routeParams: ['area' => 'titles']))->getBody();
        $titles = $this->controller(self::reviewWith(['groups' => ['titles' => 0, 'files' => 2]] + self::pageOf([], 0, 'Hidden')), overview: self::overviewOf($figures))
            ->area(new Request('GET', '/metadata-matches/titles', ['view' => 'hidden'], routeParams: ['area' => 'titles']))->getBody();
        $refreshed = $this->controller(self::reviewWith(self::pageOf([])), overview: self::overviewOf($figures))
            ->menu(new Request('GET', '/partials/metadata-matches/menu', ['view' => 'hidden', 'group' => 'files']))->getBody();

        foreach (['files' => $files, 'titles' => $titles] as $label => $body) {
            self::assertStringContainsString('<h1 class="pm-title">Hidden</h1>', $body, $label);
            self::assertStringContainsString('<title>Metadata Matches: Hidden', $body, $label);
            self::assertStringNotContainsString('<h1 class="pm-title">Title Matching</h1>', $body, $label);
            self::assertStringContainsString('<span class="option-name">Hidden</span> lists the titles and the files you hid, which no other view of <span class="option-name">Metadata Matches</span> lists until you unhide them.', $body, $label);
            self::assertMatchesRegularExpression('/<p id="review-matches-suggestion" hidden><\/p>/', $body, $label . ' shows no Suggested line.');
        }
        self::assertMatchesRegularExpression('/<h2 class="pm-view-name">Hidden Files <span/', $files);
        self::assertMatchesRegularExpression('/<h2 class="pm-view-name">Hidden Titles <span/', $titles);
        self::assertMatchesRegularExpression('/<p id="review-matches-suggestion" hidden><\/p>/', $refreshed, 'The refresh on Hidden brings the empty place.');
    }

    private static function overviewOf(MatchesFigures $figures): MatchesOverview
    {
        $model = MatchesOverviewModel::of($figures);
        $overview = self::createStub(MatchesOverview::class);
        $overview->method('page')->willReturnCallback(static fn(?ReviewMatchesQuery $query): array => ['figures' => $figures, 'overview' => $model, 'menu' => MatchesMenu::of($figures, $model, $query)]);

        return $overview;
    }

    private function controller(ProviderMatchReview $review, ?MovedTitleReview $moved = null, ?MatchesOverview $overview = null, ?CompareProviders $compare = null, ?ProviderMatchesNotifier $notifier = null): ProviderMatchController
    {
        $logger = self::createStub(LoggerInterface::class);

        return new ProviderMatchController(
            $review,
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            self::createStub(CsrfService::class),
            new MercureSettings('', null, null, false),
            new ResultHandler($logger),
            $logger,
            $moved ?? self::createStub(MovedTitleReview::class),
            $overview ?? self::createStub(MatchesOverview::class),
            $compare ?? self::createStub(CompareProviders::class),
            self::createStub(TitleModalArt::class),
            $notifier ?? new ProviderMatchesNotifier(self::createConfiguredStub(MercurePublisher::class, ['publishEvent' => Result::success()]), new ResultHandler($logger)),
        );
    }

    /** @return array{service: string, label: string, titleKind: string, state: string, text: string, decided: bool, posters: bool, candidates: list<MatchCandidate>, searchMatchId: string} */
    private static function state(string $state, bool $decided): array
    {
        return ['service' => 'themoviedb', 'label' => 'TMDB', 'titleKind' => 'movie', 'state' => $state, 'text' => 'State text.', 'decided' => $decided, 'posters' => true, 'candidates' => [], 'searchMatchId' => ''];
    }

    /**
     * @param list<MatchCandidate> $candidates
     * @param array<string, string> $ids
     * @param list<string> $otherNames
     */
    private static function row(int $titleId, string $service, array $candidates, string $state = 'review', array $ids = [], ?MatchEvidence $evidence = null, array $otherNames = [], string $title = ''): ReviewMatchRow
    {
        return new ReviewMatchRow(
            titleId: $titleId,
            service: $service,
            label: $service === 'thetvdb' ? 'TheTVDB' : 'TMDB',
            title: $title !== '' ? $title : 'Title ' . $titleId,
            folder: 'Title ' . $titleId,
            kind: MediaKind::Series,
            year: 2005,
            poster: '/media/' . $titleId . '/artwork?type=poster',
            evidence: $evidence ?? new MatchEvidence(),
            ids: $ids,
            otherNames: $otherNames,
            state: $state,
            posters: false,
            candidates: $candidates,
            idLabels: ['tmdb_id' => 'TMDB', 'tvdb_id' => 'TheTVDB'],
            idColumn: $service === 'thetvdb' ? 'tvdb_id' : 'tmdb_id',
        );
    }

    /**
     * A page of the view model.
     *
     * @param list<ReviewMatchRow> $rows
     * @return array{rows: list<ReviewMatchRow>, total: int, page: int, pages: int, label: string}
     */
    private static function pageOf(array $rows, int $total = -1, string $label = 'Missing TheTVDB'): array
    {
        $total = $total < 0 ? count($rows) : $total;

        return ['rows' => $rows, 'total' => $total, 'page' => 1, 'pages' => max(1, (int) ceil($total / 20)), 'label' => $label];
    }

    /**
     * A review service stub whose page is `$page`, and whose Missing views are TMDB's and TheTVDB's.
     *
     * @param array<string, mixed> $page
     */
    private static function reviewWith(array $page): ProviderMatchReview
    {
        $review = self::createStub(ProviderMatchReview::class);
        $review->method('page')->willReturn(Result::successWithArray($page));
        $review->method('missingProviders')->willReturn(['themoviedb', 'thetvdb']);

        return $review;
    }

    private static function candidate(?MatchCandidateFacts $facts = null): MatchCandidate
    {
        $signals = [];
        foreach (MatchSignal::cases() as $signal) {
            $signals[$signal->value] = $signal === MatchSignal::Seasons ? null : 1.0;
        }

        return new MatchCandidate('949', 'Heat', 1995, 'en', 0, $signals, 0.91, true, 'Heat', '/heat.jpg', 'A heist.', facts: $facts);
    }
}
