<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Repositories;

use App\Config\Model\MediaKind;
use App\Core\Database\QueryPlanAuditor;
use App\Core\Database\QueryPlanViolation;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\TitleSearch;
use App\Core\Utils\RowCast;
use App\Library\TitleNames\TitleNameRepository;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchCandidateFacts;
use App\MetadataProvider\Matching\MatchScorer;
use App\MetadataProvider\Matching\MatchSignal;
use App\MetadataProvider\Models\MetadataProviderMatchAttempt;
use App\MetadataProvider\Models\MetadataProviderMatchState;
use App\MetadataProvider\Repositories\MetadataProviderMatchRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Metadata Matches' queries over a real schema: Needs Review asks each connection only about the
 * kinds it names, and a Missing view lists every title a provider holds no fetched row for,
 * with what keeps it there. A title hidden for a provider leaves both and lists under Hidden.
 *
 * Connection 3 is TMDB and connection 4 TheTVDB. Titles 1 and 2 are movies, 3 and 4 series,
 * and 5 an album.
 */
final class MetadataProviderMatchRepositoryReviewTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach ([...RuntimeSchema::metadataProviderMatchStatements(), ...RuntimeSchema::metadataProviderConversionAbsenceStatements()] as $sql) {
            $this->exec($sql);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb', 'TMDB', 'themoviedb'), (4, 'tvdb', 'TheTVDB', 'thetvdb')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, tmdb_id, tvdb_id, imdb_id, created_at, updated_at) VALUES
            (1, 'Heat', '/movies/Heat (1995)', 'movie', 949, NULL, 'tt0113277', 'now', 'now'),
            (2, 'Alien', '/movies/Alien (1979)', 'movie', NULL, NULL, NULL, 'now', 'now'),
            (3, 'Dark', '/tv/Dark', 'series', NULL, 334824, NULL, 'now', 'now'),
            (4, 'Bluey', '/tv/Bluey', 'series', NULL, NULL, NULL, 'now', 'now'),
            (5, 'Abbey Road', '/music/Abbey Road', 'album', NULL, NULL, NULL, 'now', 'now')");
    }

    public function testNeedsReviewAsksEachConnectionOnlyAboutTheKindsItNames(): void
    {
        $this->seedAttempt(3, 2, 'review', '2026-11-01');
        $this->seedAttempt(3, 4, 'review', '2026-11-02');
        $this->seedAttempt(4, 2, 'review', '2026-11-03');
        $this->seedAttempt(4, 4, 'review', '2026-11-04');
        $matches = $this->repository();
        $scope = [3 => [MediaKind::Movie], 4 => [MediaKind::Series]];

        self::assertSame(2, $matches->reviewCount($scope)->getValue());
        self::assertSame([[3, 2], [4, 4]], array_map(static fn(array $row): array => [$row['connectionId'], $row['mediaTitleId']], $matches->reviewPage($scope, 10, 0)->getValue()));
        self::assertSame(4, $matches->reviewCount([3 => [MediaKind::Movie, MediaKind::Series], 4 => [MediaKind::Movie, MediaKind::Series]])->getValue(), 'Both kinds required on both providers asks about all four.');
        self::assertSame(0, $matches->reviewCount([3 => [], 4 => []])->getValue(), 'A connection required for nothing asks about nothing.');
        self::assertSame(0, $matches->reviewCount([])->getValue());
    }

    public function testAReviewRowCarriesTheIdsTheTitleHolds(): void
    {
        $this->seedAttempt(3, 1, 'review', '2026-11-01');

        $row = $this->repository()->reviewPage([3 => [MediaKind::Movie]], 10, 0)->getValue()[0] ?? null;

        self::assertSame(['tmdb_id' => '949', 'imdb_id' => 'tt0113277'], $row['ids'] ?? null);
    }

    public function testACandidateKeepsWhatItWasScoredOnAndTheIdsItLinks(): void
    {
        $signals = array_fill_keys(array_map(static fn(MatchSignal $signal): string => $signal->value, MatchSignal::cases()), null);
        $facts = new MatchCandidateFacts('Dark', 2017, ['Dark', 'Dunkel'], true, 3420.0, [1 => 10, 2 => 8], 'dark');
        $attempt = new MetadataProviderMatchAttempt(3, 'h', MetadataProviderMatchState::Review, '', 0.7, [
            new MatchCandidate('334824', 'Dark', 2017, 'deu', 0, $signals, 0.7, true, externalIds: ['tmdb' => '70523'], facts: $facts),
            new MatchCandidate('1', 'Dark Matter', 2015, 'eng', 1, $signals, 0.4, false),
        ]);
        $matches = $this->repository();
        self::assertTrue($matches->record(4, [$attempt])->isSuccess());

        $read = $matches->candidates(4, [3])->getValue()[3] ?? [];

        self::assertCount(2, $read);
        self::assertEquals($facts, $read[0]->facts);
        self::assertSame(['tmdb' => '70523'], $read[0]->externalIds);
        self::assertNull($read[1]->facts, 'A candidate recorded without facts reads back without them.');
        self::assertSame([], $read[1]->externalIds);
        $this->exec("UPDATE runtime.metadataprovider_match_candidates SET facts_json = '{}' WHERE rank = 0");
        self::assertNull(($matches->candidates(4, [3])->getValue()[3] ?? [])[0]->facts ?? null, 'A candidate stored before facts were kept holds none.');
    }

    /**
     * Candidates are stored best first, and each reads back with its place in the provider's
     * answer, which its Rank signal holds, so Details names the place the Rank score was given for.
     */
    public function testAnAttemptWhoseWriteFailsPartwayLeavesNothingOfItself(): void
    {
        $signals = array_fill_keys(array_map(static fn(MatchSignal $signal): string => $signal->value, MatchSignal::cases()), null);
        $matches = $this->repository();
        self::assertTrue($matches->record(4, [new MetadataProviderMatchAttempt(3, 'old', MetadataProviderMatchState::Review, '', 0.6, [
            new MatchCandidate('10', 'Dark Waters', 2019, 'eng', 0, $signals, 0.6, false),
        ])])->isSuccess());
        // The second candidate of the new attempt cannot be written, as when a task is stopped mid-write.
        $this->exec("CREATE TRIGGER runtime.fail_second_candidate BEFORE INSERT ON metadataprovider_match_candidates
                     WHEN NEW.rank = 1 BEGIN SELECT RAISE(ABORT, 'stopped'); END");

        $recorded = $matches->record(4, [new MetadataProviderMatchAttempt(3, 'new', MetadataProviderMatchState::Review, '', 0.7, [
            new MatchCandidate('334824', 'Dark', 2017, 'deu', 0, $signals, 0.7, true),
            new MatchCandidate('1', 'Dark Matter', 2015, 'eng', 1, $signals, 0.4, false),
        ])]);

        self::assertTrue($recorded->isFailure());
        self::assertSame([['inputs_hash' => 'old']], $this->rows('SELECT inputs_hash FROM runtime.metadataprovider_match_attempts WHERE connection_id = 4 AND media_title_id = 3'));
        self::assertSame([['provider_id' => '10']], $this->rows('SELECT provider_id FROM runtime.metadataprovider_match_candidates WHERE connection_id = 4 AND media_title_id = 3'), 'The earlier attempt keeps its candidates.');
    }

    public function testForgettingThatFailsPartwayKeepsTheAttemptWithItsCandidates(): void
    {
        $signals = array_fill_keys(array_map(static fn(MatchSignal $signal): string => $signal->value, MatchSignal::cases()), null);
        $matches = $this->repository();
        self::assertTrue($matches->record(4, [new MetadataProviderMatchAttempt(3, 'h', MetadataProviderMatchState::Review, '', 0.6, [
            new MatchCandidate('10', 'Dark Waters', 2019, 'eng', 0, $signals, 0.6, false),
        ])])->isSuccess());
        $this->exec("CREATE TRIGGER runtime.fail_attempt_delete BEFORE DELETE ON metadataprovider_match_attempts BEGIN SELECT RAISE(ABORT, 'stopped'); END");

        self::assertTrue($matches->forget(4, [3])->isFailure());
        self::assertCount(1, $this->rows('SELECT 1 FROM runtime.metadataprovider_match_candidates WHERE connection_id = 4 AND media_title_id = 3'), 'A title in review never loses its candidates without its attempt.');
    }

    public function testAStoredCandidateKeepsItsPlaceInTheProvidersAnswer(): void
    {
        $signals = static fn(int $rank): array => [MatchSignal::Rank->value => MatchScorer::rank($rank)];
        $attempt = new MetadataProviderMatchAttempt(3, 'h', MetadataProviderMatchState::Review, '', 0.7, [
            new MatchCandidate('20', 'Waves of Life', 2017, 'th', 1, $signals(1), 0.7, true),
            new MatchCandidate('30', 'Sound Waves', 2017, 'en', 2, $signals(2), 0.5, true),
            new MatchCandidate('10', 'New Wave Warriors', 2017, 'en', 0, $signals(0), 0.4, true),
            new MatchCandidate('40', 'Wave', 2017, 'en', 3, [MatchSignal::Rank->value => null], 0.3, true),
        ]);
        $matches = $this->repository();
        self::assertTrue($matches->record(4, [$attempt])->isSuccess());

        $read = $matches->candidates(4, [3])->getValue()[3] ?? [];

        self::assertSame(['20', '30', '10', '40'], array_map(static fn(MatchCandidate $candidate): string => $candidate->providerId, $read), 'Best first, as stored.');
        self::assertSame([1, 2, 0, 3], array_map(static fn(MatchCandidate $candidate): int => $candidate->rank, $read), 'A candidate with no Rank signal keeps its place in the list.');
    }

    public function testHeldIdsAreTheIdsOneTitleHolds(): void
    {
        self::assertSame(['tmdb_id' => '949', 'imdb_id' => 'tt0113277'], $this->repository()->heldIds(1)->getValue());
        self::assertSame([], $this->repository()->heldIds(99)->getValue());
    }

    public function testAMissingViewListsEveryMovieAndSeriesTheProviderHoldsNoFetchedRowFor(): void
    {
        $this->fetched(4, 3);
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, failed_at, created_at, updated_at)
                     VALUES (4, 4, 'thetvdb', '1', 'search', '2026-11-01', 'now', 'now')");
        $matches = $this->repository();

        self::assertSame(3, $matches->missingCount('thetvdb', [4], [MediaKind::Movie, MediaKind::Series])->getValue(), 'The album is never listed, and a failed fetch still misses.');
        self::assertSame(['Alien', 'Bluey', 'Heat'], array_column($matches->missingPage('thetvdb', [4], [MediaKind::Movie, MediaKind::Series], 10, 0)->getValue(), 'title'), 'By title.');
        self::assertSame(['Bluey'], array_column($matches->missingPage('thetvdb', [4], [MediaKind::Series], 10, 0)->getValue(), 'title'));
        self::assertSame(['Bluey'], array_column($matches->missingPage('thetvdb', [4], [MediaKind::Movie, MediaKind::Series], 1, 1)->getValue(), 'title'), 'The page is a slice.');
    }

    /**
     * Matched is what Missing leaves: every movie and series a connection of the provider holds a
     * fetched row for, a hidden one too, because hiding is about what is missing, and never a
     * confirmed match whose record the provider no longer holds, which Missing lists.
     */
    public function testAMatchedViewListsEveryTitleTheProviderHoldsAFetchedRowFor(): void
    {
        $this->fetched(4, 1);
        $this->fetched(4, 3);
        $this->fetched(4, 4);
        $this->fetched(4, 5);
        $this->fetched(3, 2);
        $this->hide(3, 'thetvdb');
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES (4, 'thetvdb', '353968', 'now'), (1, 'thetvdb', '70', 'now')");
        $this->exec("INSERT INTO runtime.metadataprovider_conversion_absences (connection_id, conversion_key, asked_at) VALUES (4, 'series:tvdb:353968', 'now')");
        $matches = $this->repository();
        $both = [MediaKind::Movie, MediaKind::Series];
        $schemes = ['thetvdb' => 'tvdb'];

        self::assertSame(['Dark', 'Heat'], array_column($matches->matchedPage('thetvdb', [4], $both, 10, 0, null, $schemes)->getValue(), 'title'), 'Bluey\'s record is gone, the album is never listed, and Alien is only on TMDB.');
        self::assertSame(2, $matches->matchedCount('thetvdb', [4], $both, null, $schemes)->getValue());
        self::assertSame(3, $matches->matchedCount('thetvdb', [4], $both)->getValue(), 'Without the scheme no record counts as gone.');
        self::assertSame(['Dark'], array_column($matches->matchedPage('thetvdb', [4], [MediaKind::Series], 10, 0, null, $schemes)->getValue(), 'title'));
        self::assertSame(['Heat'], array_column($matches->matchedPage('thetvdb', [4], $both, 1, 1, null, $schemes)->getValue(), 'title'), 'The page is a slice.');
        self::assertSame(['Heat'], array_column($matches->matchedPage('thetvdb', [4], $both, 10, 0, TitleSearch::of('heat'), $schemes)->getValue(), 'title'));
        $heat = $matches->matchedPage('thetvdb', [4], $both, 10, 0, TitleSearch::of('heat'), $schemes)->getValue()[0];
        self::assertSame(['70', 4], [$heat['confirmedId'], $heat['connectionId']], 'A row says whether a person confirmed the match.');
        self::assertSame(1, $matches->matchedCount('themoviedb', [3], $both)->getValue());
    }

    public function testAMissingRowSaysWhatKeepsItUnmatched(): void
    {
        $this->seedAttempt(4, 1, 'not_found', '2026-11-01');
        $this->seedAttempt(4, 2, 'review', '2026-11-01');
        $this->seedAttempt(3, 3, 'review', '2026-11-01');
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, not_on_provider_at, not_on_provider_folder) VALUES (3, 'thetvdb', 'now', 'Dark')");
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES (4, 'thetvdb', '353968', 'now')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, failed_at, created_at, updated_at)
                     VALUES (4, 4, 'thetvdb', '353968', 'user', '2026-11-01', 'now', 'now')");

        $rows = [];
        foreach ($this->repository()->missingPage('thetvdb', [4], [MediaKind::Movie, MediaKind::Series], 10, 0)->getValue() as $row) {
            $rows[$row['title']] = [$row['attemptState'], $row['fetchFailed'], $row['confirmedId'], $row['notOnProviderFolder']];
        }

        self::assertSame([
            'Alien' => [MetadataProviderMatchState::Review, false, '', null],
            'Bluey' => [null, true, '353968', null],
            'Dark'  => [null, false, '', 'Dark'],
            'Heat'  => [MetadataProviderMatchState::NotFound, false, '', null],
        ], $rows, "TMDB's attempt on Dark is not TheTVDB's.");
    }

    public function testAHiddenTitleLeavesNeedsReviewAndMissingForItsProviderOnly(): void
    {
        $this->seedAttempt(3, 2, 'review', '2026-11-01');
        $this->seedAttempt(4, 2, 'review', '2026-11-02');
        $this->hide(2, 'thetvdb');
        $matches = $this->repository();
        $scope = [3 => [MediaKind::Movie], 4 => [MediaKind::Movie]];

        self::assertSame([[3, 2]], array_map(static fn(array $row): array => [$row['connectionId'], $row['mediaTitleId']], $matches->reviewPage($scope, 10, 0)->getValue()), 'TMDB still asks about the title TheTVDB hides.');
        self::assertSame(1, $matches->reviewCount($scope)->getValue());
        self::assertSame(['Bluey', 'Dark', 'Heat'], array_column($matches->missingPage('thetvdb', [4], [MediaKind::Movie, MediaKind::Series], 10, 0)->getValue(), 'title'));
        self::assertSame(3, $matches->missingCount('thetvdb', [4], [MediaKind::Movie, MediaKind::Series])->getValue());
        self::assertSame(4, $matches->missingCount('themoviedb', [3], [MediaKind::Movie, MediaKind::Series])->getValue());
    }

    public function testHiddenListsEveryProvidersHiddenTitleUntilItIsMatched(): void
    {
        $this->seedAttempt(4, 2, 'review', '2026-11-02');
        $this->hide(2, 'thetvdb');
        $this->hide(3, 'themoviedb');
        $this->hide(1, 'themoviedb');
        $this->fetched(3, 1);
        $matches = $this->repository();
        $services = ['themoviedb' => [3], 'thetvdb' => [4]];

        $rows = $matches->hiddenPage($services, [MediaKind::Movie, MediaKind::Series], 10, 0)->getValue();

        self::assertSame([['Alien', 4, MetadataProviderMatchState::Review], ['Dark', 3, null]], array_map(static fn(array $row): array => [$row['title'], $row['connectionId'], $row['attemptState']], $rows), 'Heat has its TMDB match, so it leaves Hidden.');
        self::assertSame(2, $matches->hiddenCount($services, [MediaKind::Movie, MediaKind::Series])->getValue());
        self::assertSame(1, $matches->hiddenCount($services, [MediaKind::Series])->getValue());
        self::assertSame(['Dark'], array_column($matches->hiddenPage($services, [MediaKind::Movie, MediaKind::Series], 1, 1)->getValue(), 'title'), 'The page is a slice over both providers.');
        self::assertSame([], $matches->hiddenPage([], [MediaKind::Movie], 10, 0)->getValue());
    }

    /**
     * Hidden starts from the hidden choices, so it looks titles up by id. A Missing view has to
     * scan the titles, which shows the auditor sees a scan when there is one.
     */
    public function testHiddenLooksTitlesUpByIdWhileAMissingViewScansThem(): void
    {
        $this->db->setAuditor(new QueryPlanAuditor($this->logger));
        $matches = $this->repository();
        $services = ['themoviedb' => [3], 'thetvdb' => [4]];
        $both = [MediaKind::Movie, MediaKind::Series];

        QueryPlanAuditor::startCollecting();
        try {
            self::assertTrue($matches->hiddenCount($services, $both)->isSuccess());
            self::assertTrue($matches->hiddenPage($services, $both, 20, 0)->isSuccess());
            $hidden = QueryPlanAuditor::stopCollecting();
            QueryPlanAuditor::startCollecting();
            self::assertTrue($matches->missingCount('thetvdb', [4], $both)->isSuccess());
            $missing = QueryPlanAuditor::stopCollecting();
        } finally {
            QueryPlanAuditor::stopCollecting();
        }

        self::assertSame(0, self::titleScans($hidden));
        self::assertSame(1, self::titleScans($missing));
    }

    /**
     * A count of Title Matching reads the titles a provider holds a fetched row for once, from the
     * index of fetched rows, and never looks each title up in `metadataprovider_titles`, which on a
     * large library read a row of the table for each of about 46,000 titles. Not Found starts from
     * the titles the matcher found nothing for, which are few. The plans are those of a database
     * without statistics, which a fresh install has.
     */
    public function testTheCountsReadTheFetchedRowsOnceFromTheirIndex(): void
    {
        $this->fetched(3, 1);
        $this->seedAttempt(3, 2, 'not_found', '2026-11-01');
        $matches = $this->repository();
        $both = [MediaKind::Movie, MediaKind::Series];
        $schemes = ['themoviedb' => 'tmdb'];

        [, $texts] = $this->db->recordingStatements(static function () use ($matches, $both, $schemes): void {
            self::assertSame(3, $matches->missingCount('themoviedb', [3], $both, null, $schemes)->getValue());
            self::assertSame(1, $matches->matchedCount('themoviedb', [3], $both, null, $schemes)->getValue());
            self::assertSame(3, $matches->lackingCount(['themoviedb' => [[3], $both]], $schemes)->getValue());
            self::assertSame(['themoviedb' => 0], $matches->missingCounts(['themoviedb' => [[3], $both]], MetadataProviderMatchRepository::ONLY_FETCH_FAILED)->getValue());
            self::assertSame(['themoviedb' => 1], $matches->missingCounts(['themoviedb' => [[3], $both]], MetadataProviderMatchRepository::ONLY_NOT_FOUND)->getValue());
        });
        $counts = array_values(array_filter($texts, static fn(string $text): bool => str_starts_with($text, 'SELECT COUNT(*)')));
        self::assertCount(5, $counts);

        foreach ($counts as $text) {
            $plan = $this->planOf($text);
            $reads = array_values(array_filter($plan, static fn(string $line): bool => preg_match('/^(SEARCH|SCAN) r /', $line) === 1));
            if (str_contains($text, 'nfa')) {
                self::assertMatchesRegularExpression('/^(SEARCH|SCAN) nfa /', $plan[0] ?? '', 'Not Found starts from the attempts: ' . implode("\n", $plan));

                continue;
            }
            self::assertNotSame([], $reads, implode("\n", $plan));
            foreach ($reads as $line) {
                self::assertStringContainsString('idx_metadataprovider_titles_fetched (connection_id=?)', $line, implode("\n", $plan));
            }
        }
    }

    /** @return list<string> The plan of a statement the repository ran, its values left unbound. */
    private function planOf(string $sql): array
    {
        $plan = $this->db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($plan, $this->db->lastErrorMsg());
        $details = [];
        while (($row = $plan->fetchArray(SQLITE3_ASSOC)) !== false) {
            $details[] = RowCast::string($row['detail'] ?? null);
        }

        return $details;
    }

    /** @param list<QueryPlanViolation> $violations */
    private static function titleScans(array $violations): int
    {
        return count(array_filter($violations, static fn(QueryPlanViolation $violation): bool => $violation->rule === QueryPlanViolation::RULE_SCAN && $violation->table === 'media_titles'));
    }

    public function testOtherNamesAreTheOriginalAndAlternateNamesOfEverySourceOnce(): void
    {
        $this->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, language, name, name_normalized) VALUES
            (3, 4, 'alternate', NULL, 'Dark (2017)', 'dark 2017'),
            (3, 4, 'original', 'de', 'Dark', 'dark'),
            (3, 3, 'alternate', NULL, 'Dark (2017)', 'dark 2017'),
            (3, 3, 'translation', 'fr', 'Dark FR', 'dark fr')");

        $names = (new TitleNameRepository($this->main, $this->logger, $this->factory))->otherNamesFor([3, 4])->getValue();

        self::assertSame([3 => ['Dark', 'Dark (2017)']], $names);
    }

    private function repository(): MetadataProviderMatchRepository
    {
        return new MetadataProviderMatchRepository($this->main, $this->logger, $this->factory);
    }

    private function seedAttempt(int $connectionId, int $titleId, string $state, string $at): void
    {
        $this->exec("INSERT INTO runtime.metadataprovider_match_attempts (connection_id, media_title_id, inputs_hash, state, provider_id, attempted_at)
                     VALUES ($connectionId, $titleId, 'h', '$state', '', '$at')");
    }

    private function hide(int $titleId, string $service): void
    {
        self::assertTrue((new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory))->setHidden($titleId, $service, true)->isSuccess());
    }

    private function fetched(int $connectionId, int $titleId): void
    {
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at)
                     VALUES ($titleId, $connectionId, 'x', '1', 'source_id', 'now', 'now', 'now')");
    }
}
