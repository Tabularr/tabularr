<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Model\MediaKind;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchCandidateFacts;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\Matching\MatchSignal;
use App\Web\Presenters\ReviewMatchDetails;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The list of possible matches as drawn, which Metadata Matches and the match box of a title's
 * own page share: each candidate's columns, its Fix button, its own Details toggle, and the
 * names Search Match offers under its field.
 */
final class ProviderMatchCandidatesViewTest extends TestCase
{
    /**
     * The score has a grid cell of its own after the candidate's summary, so it stands in the same
     * place in every box, rather than after the candidate's name, whose length moves it.
     */
    public function testTheScoreStandsInAColumnOfItsOwn(): void
    {
        $html = $this->candidates([self::candidate('949', 'Heat'), self::candidate('950', 'A Much Longer Name of a Film')]);

        self::assertSame(2, preg_match_all('~</div>\s*<b class="pm-score" data-tooltip="The match score">Score 80%</b>~', $html), 'The score follows the summary, not the name.');
        self::assertStringNotContainsString('<div class="pm-candidate-head">', $html);
        self::assertSame(2, preg_match_all('~<b class="pm-score" data-tooltip="The match score">Score 80%</b>\s*<button type="button" class="pm-candidate-toggle"~', $html), 'The score stands beside the chevron and Confirm, in the same row.');
    }

    /**
     * A candidate's Edit on TMDB or Edit on TVDB follows its name, always in view, and opens the
     * title's edit page on the provider's site in a new tab, so a person corrects the record there
     * for everybody. It is a quiet button, which shows a border only under the pointer.
     */
    public function testEachCandidateHasAnEditButtonAfterItsName(): void
    {
        $movie = $this->candidates([self::candidate('949', 'Heat')]);
        $series = $this->candidates([self::candidate('40075', 'Gravity Falls')], kind: MediaKind::Series);
        $tvdbMovie = $this->candidates([self::candidate('12', 'Heat', slug: 'heat')], service: 'thetvdb');
        $tvdbNoSlug = $this->candidates([self::candidate('12', 'Heat')], service: 'thetvdb');

        self::assertMatchesRegularExpression('~<span class="pm-candidate-title"><bdi>Heat \(1995\)</bdi></span>\s*<a class="btn btn--xs btn--quiet btn--faint pm-site-edit" href="https://www\.themoviedb\.org/movie/949/edit" target="_blank" rel="noreferrer noopener" data-tooltip="Correct this record on TMDB for everybody"><i class="fa-solid fa-pen" aria-hidden="true"></i> Edit on TMDB</a>~', $movie);
        self::assertStringNotContainsString('>Fix<', $movie, 'The button says where it edits, not Fix.');
        self::assertStringContainsString('href="https://www.themoviedb.org/tv/40075/edit"', $series);
        self::assertStringContainsString('href="https://thetvdb.com/movies/heat/edit"', $tvdbMovie);
        self::assertStringNotContainsString('pm-site-edit', $tvdbNoSlug, 'TheTVDB names a movie\'s edit page by its slug, so a candidate without one has no Edit on TVDB.');
        self::assertStringNotContainsString('pm-edit', $movie, 'The pencil is gone; the table after Confirm takes its place.');
    }

    /** Where the TMDB logo shows, it names the provider by itself, with its name as the label. */
    public function testTheLogoNamesTheProviderWithoutTheWordBesideIt(): void
    {
        $html = $this->candidates([self::candidate('949', 'Heat')]);

        self::assertStringContainsString('<th scope="col"><span class="logo pm-details-mark" data-logo="tmdb" role="img" aria-label="TMDB"></span></th>', $html);
        self::assertStringNotContainsString('</span>TMDB', $html);
    }

    /**
     * Each candidate has its own Details toggle at the right edge of its summary, before Confirm's
     * column: a double chevron with no text and an accessible label, which says whether it is open.
     */
    public function testEachCandidateHasItsOwnDetailsToggle(): void
    {
        $html = $this->candidates([self::candidate('949', 'Heat'), self::candidate('950', 'Heat 2')]);
        $dialog = $this->candidates([self::candidate('949', 'Heat')], from: 'detail');

        self::assertSame(2, preg_match_all('~<button type="button" class="pm-candidate-toggle" aria-expanded="false" aria-label="Details of Heat( 2)? \(1995\), TMDB 9(49|50)" data-action="review-matches.candidate-details" data-on-mount="review-matches.candidate-details-mount"><i class="fa-solid fa-angles-down" aria-hidden="true"></i></button>\s*<button type="button" class="btn btn--sm btn--primary pm-confirm"~', $html));
        self::assertStringNotContainsString('pm-candidate-toggle', $dialog, 'The match box of a title\'s page draws no Details, so it has no toggle.');
    }

    /**
     * Two candidates with the same name and year are told apart by their Details labels, which
     * name the provider and its ID, so a screen reader reads which one each toggle opens.
     */
    public function testTwoCandidatesWithTheSameNameHaveDifferentDetailsLabels(): void
    {
        $html = $this->candidates([self::candidate('949', 'Heat'), self::candidate('1949', 'Heat')]);

        self::assertStringContainsString('aria-label="Details of Heat (1995), TMDB 949"', $html);
        self::assertStringContainsString('aria-label="Details of Heat (1995), TMDB 1949"', $html);
    }

    /**
     * A movie has no seasons, so its candidates leave the Seasons signal out of their row of signals,
     * where it could only ever read "Seasons unknown", and a series keeps it.
     */
    public function testAMoviesCandidateNamesNoSeasonsSignal(): void
    {
        $movie = $this->candidates([self::candidate('949', 'Heat')]);
        $series = $this->candidates([self::candidate('40075', 'Gravity Falls')], kind: MediaKind::Series);

        self::assertStringContainsString('<li class="pm-signal">Title 100%</li>', $movie);
        self::assertStringContainsString('<li class="pm-signal is-unknown">Runtime unknown</li>', $movie);
        self::assertStringNotContainsString('Seasons', $movie);
        self::assertStringContainsString('<li class="pm-signal is-unknown">Seasons unknown</li>', $series);
    }

    /**
     * Search Match offers each other name Tabularr has for the title under its field, as buttons
     * that fill the field and search at once.
     */
    public function testSearchMatchOffersTheTitlesOtherNames(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/provider-match-rematch.php', [
            'titleId' => 7, 'service' => 'themoviedb', 'label' => 'TMDB', 'titleKind' => 'movie', 'from' => 'review', 'names' => ['Heat', 'Ограбление "века"'],
        ]);
        $none = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/provider-match-rematch.php', [
            'titleId' => 7, 'service' => 'themoviedb', 'label' => 'TMDB', 'titleKind' => 'movie', 'from' => 'review', 'names' => [],
        ]);

        self::assertMatchesRegularExpression('~<p class="pm-try"><span class="pm-try-lead">Try searching for:</span> <button type="button" class="pm-try-name" data-action="provider-match.try-name" data-try-field="pm-rematch-review-7-themoviedb"><bdi>Heat</bdi></button><button type="button" class="pm-try-name" data-action="provider-match.try-name" data-try-field="pm-rematch-review-7-themoviedb"><bdi>Ограбление &quot;века&quot;</bdi></button></p>~u', $html);
        self::assertStringNotContainsString(' · ', $html, 'No dot stands between the names, which the space between them parts.');
        self::assertStringNotContainsString('Try searching for', $none);
    }

    /** @param list<MatchCandidate> $candidates */
    private function candidates(array $candidates, string $service = 'themoviedb', MediaKind $kind = MediaKind::Movie, string $from = 'review'): string
    {
        $label = $service === 'thetvdb' ? 'TVDB' : 'TMDB';
        $details = $from === 'review' ? new ReviewMatchDetails($service, $label, $kind, new MatchEvidence(), [], ['tmdb_id' => 'TMDB', 'tvdb_id' => 'TVDB'], $service === 'thetvdb' ? 'tvdb_id' : 'tmdb_id') : null;

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/provider-match-candidates.php', [
            'titleId' => 7, 'service' => $service, 'titleKind' => $kind->value, 'posters' => false, 'candidates' => $candidates, 'from' => $from, 'empty' => 'None.', 'details' => $details,
        ]);
    }

    private static function candidate(string $id, string $title, string $slug = ''): MatchCandidate
    {
        return new MatchCandidate($id, $title, 1995, 'en', 0, [MatchSignal::Title->value => 1.0], 0.8, true, facts: new MatchCandidateFacts('Heat', 1995, [$title], false, slug: $slug));
    }
}
