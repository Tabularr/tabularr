<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Identity\PeopleRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Owed\OwedWorkLedger;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MetadataProviderMatcher;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderMatchDecisions;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\MetadataProviderCandidate;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Repositories\MatchEvidenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderMatchRepository;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;
use Tests\Support\StubConnectionRegistry;

/**
 * A person's match decisions over a real schema: what each one records, what it deletes and
 * owes, which attempts it forgets, and what Search Match finds by id, by address and by name.
 */
final class MetadataProviderMatchDecisionsTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-14 12:00:00';

    private const string SERVICE = FakeMetadataProviderTitles::TYPE;

    private FakeMetadataProviderTitles $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::metadataProviderMatchStatements() as $sql) {
            $this->exec($sql);
        }
        $this->provider = new FakeMetadataProviderTitles();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, '" . self::SERVICE . "', 'TMDB', '" . self::SERVICE . "')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/movies/Heat (1995)', 'movie', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO runtime.metadataprovider_match_attempts (connection_id, media_title_id, inputs_hash, state, provider_id, score, attempted_at) VALUES (3, 1, 'h', 'review', '', NULL, '" . self::NOW . "')");
        $this->exec("INSERT INTO runtime.metadataprovider_match_candidates (connection_id, media_title_id, rank, provider_id, title, original_title, year, original_language, poster_path, overview, score, signals_json) VALUES (3, 1, 0, '949', 'Heat', 'Heat', 1995, 'en', '', '', 0.8, '{}')");
    }

    public function testConfirmRecordsTheIdAndDropsTheTitleFromReview(): void
    {
        $done = $this->decisions()->confirm(1, self::SERVICE, ' 949 ');

        self::assertTrue($done->isSuccess(), $done->getMessage());
        self::assertSame([1 => '949'], $this->choices()->confirmedIds(self::SERVICE, [1])->getValue());
        self::assertSame([], $this->rows('SELECT * FROM runtime.metadataprovider_match_attempts'));
        self::assertSame([], $this->rows('SELECT * FROM runtime.metadataprovider_match_candidates'));
    }

    public function testEveryDecisionRefusesANameThatIsNoMetadataProvider(): void
    {
        $decisions = $this->decisions();

        foreach ([
            'confirm'     => $decisions->confirm(1, 'sonarr', '949'),
            'not on'      => $decisions->markNotOnProvider(1, 'not-a-provider'),
            'clear'       => $decisions->clear(1, ''),
        ] as $label => $done) {
            self::assertTrue($done->isInvalidArgumentFailure(), $label);
        }
        self::assertSame([], $this->rows('SELECT * FROM metadataprovider_title_choices'), 'No choice row is written for a name that is no provider.');
        self::assertCount(1, $this->rows('SELECT * FROM runtime.metadataprovider_match_attempts'));
    }

    public function testConfirmRefusesAnIdThatIsNoNumber(): void
    {
        $done = $this->decisions()->confirm(1, self::SERVICE, 'tt0113277');

        self::assertTrue($done->isInvalidArgumentFailure());
        self::assertSame([], $this->choices()->confirmedIds(self::SERVICE, [1])->getValue());
        self::assertCount(1, $this->rows('SELECT * FROM runtime.metadataprovider_match_attempts'));
    }

    public function testNotOnProviderDeletesWhatTheProviderWroteAndOwesAMerge(): void
    {
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, created_at, updated_at) VALUES (1, 3, '" . self::SERVICE . "', '1', 'search', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, name, name_normalized) VALUES (1, 3, 'original', 'Wrong', 'wrong')");
        $people = new PeopleRepository($this->main, $this->factory, $this->logger);
        $written = $people->replaceProviderTitlePeople(1, 3, [['name' => 'Someone', 'role_kind' => 'actor', 'character_name' => '', 'provider_person_id' => '7', 'provider_photo_path' => '']], self::NOW);
        self::assertSame(1, $written->getValue());

        $done = $this->decisions()->markNotOnProvider(1, self::SERVICE);

        self::assertTrue($done->isSuccess(), $done->getMessage());
        self::assertSame([1 => 'Heat (1995)'], $this->choices()->notOnProvider(self::SERVICE, [1])->getValue());
        self::assertSame([], $this->rows('SELECT * FROM metadataprovider_titles'));
        self::assertSame([], $this->rows('SELECT * FROM media_title_names'));
        self::assertSame([], $this->rows('SELECT * FROM media_title_people'));
        self::assertSame([], $this->rows('SELECT * FROM people'));
        self::assertSame([1], array_map(static fn(array $row): int => RowCast::int($row['media_title_id'] ?? null), $this->rows('SELECT media_title_id FROM owed_title_merges')));
        self::assertSame([], $this->rows('SELECT * FROM runtime.metadataprovider_match_attempts'));
    }

    public function testNotOnProviderDeletesTheRowsOfAConnectionThatIsOffToo(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'tmdb-off', 'TMDB Off', '" . self::SERVICE . "')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at) VALUES (1, 5, '" . self::SERVICE . "', '1', 'search', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, name, name_normalized) VALUES (1, 5, 'original', 'Wrong', 'wrong')");

        $done = $this->decisions()->markNotOnProvider(1, self::SERVICE);

        self::assertTrue($done->isSuccess(), $done->getMessage());
        self::assertSame([], $this->rows('SELECT * FROM metadataprovider_titles'), 'A connection that is off keeps no row the merge could read.');
        self::assertSame([], $this->rows('SELECT * FROM media_title_names'));
    }

    public function testClearForgetsAConfirmedMatch(): void
    {
        self::assertTrue($this->decisions()->confirm(1, self::SERVICE, '949')->isSuccess());

        $done = $this->decisions()->clear(1, self::SERVICE);

        self::assertTrue($done->isSuccess(), $done->getMessage());
        self::assertSame([], $this->choices()->confirmedIds(self::SERVICE, [1])->getValue());
    }

    /**
     * A second Confirm of the match a title already has, from a second tab or a second click,
     * changes nothing, so the caller sends no fetch and no media server refresh for it. A Confirm
     * of another record of the provider still changes the match.
     */
    public function testConfirmingTheMatchATitleAlreadyHasChangesNothing(): void
    {
        self::assertTrue($this->decisions()->confirm(1, self::SERVICE, '949')->isSuccess());
        $this->exec("INSERT INTO runtime.metadataprovider_match_attempts (connection_id, media_title_id, inputs_hash, state, provider_id, score, attempted_at) VALUES (3, 1, 'h2', 'matched', '949', 0.9, '" . self::NOW . "')");

        $again = $this->decisions()->confirm(1, self::SERVICE, ' 949 ');

        self::assertTrue($again->isNoOp(), $again->getMessage());
        self::assertCount(1, $this->rows('SELECT * FROM runtime.metadataprovider_match_attempts'), 'A Confirm that changes nothing leaves what a later pass wrote.');
        self::assertTrue($this->decisions()->confirm(1, self::SERVICE, '5000')->isSuccess());
        self::assertTrue($this->decisions()->confirm(1, self::SERVICE, '5000')->isNoOp());
        self::assertSame([1 => '5000'], $this->choices()->confirmedIds(self::SERVICE, [1])->getValue());
    }

    public function testConfirmingReplacesNotOnProvider(): void
    {
        self::assertTrue($this->decisions()->markNotOnProvider(1, self::SERVICE)->isSuccess());

        self::assertTrue($this->decisions()->confirm(1, self::SERVICE, '949')->isSuccess());

        self::assertSame([], $this->choices()->notOnProvider(self::SERVICE, [1])->getValue());
        self::assertSame([1 => '949'], $this->choices()->confirmedIds(self::SERVICE, [1])->getValue());
    }

    public function testRematchByAddressReadsThatTitleAlone(): void
    {
        $this->provider->titles['movie:949'] = FakeMetadataProviderTitles::title('949', MediaKind::Movie, 'Heat', 'en', 1995);
        $this->provider->addresses['movie:https://www.themoviedb.org/movie/949-heat'] = '949';

        $found = $this->decisions()->search(1, self::SERVICE, 'https://www.themoviedb.org/movie/949-heat');

        self::assertTrue($found->isSuccess(), $found->getMessage());
        self::assertSame(['949'], array_map(static fn($candidate): string => $candidate->providerId, $found->getValue()));
        self::assertSame([], $this->provider->searched);
        self::assertSame(['movie:949'], $this->provider->episodeLengthRequests, 'A candidate is judged by the usual length of its episodes, which its one request brings along.');
        self::assertSame(['movie:949'], $this->provider->fetched);
    }

    public function testRematchByIdKeepsWhatItWasScoredOnAndTheSlugTheEditPageNeeds(): void
    {
        $this->provider->titles['movie:2187'] = new MetadataProviderTitle('2187', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en', alternateTitles: ['Heat 1995'], externalIds: ['tmdb' => '949'], durationSeconds: 10200.0, slug: 'heat');

        $found = $this->decisions()->search(1, self::SERVICE, '2187');

        self::assertTrue($found->isSuccess(), $found->getMessage());
        $candidate = $found->getValue()[0] ?? null;
        self::assertInstanceOf(MatchCandidate::class, $candidate);
        self::assertSame(['tmdb' => '949'], $candidate->externalIds);
        self::assertSame(['Heat', 1995, ['Heat', 'Heat 1995'], true, 10200.0, 'heat'], [
            $candidate->facts?->searchedName, $candidate->facts?->searchedYear, $candidate->facts?->names,
            $candidate->facts?->detailsRead, $candidate->facts?->runtimeSeconds, $candidate->facts?->slug,
        ]);
    }

    public function testRematchByAnAddressTheProviderDoesNotReadFindsNothingAndSearchesNothing(): void
    {
        $found = $this->decisions()->search(1, self::SERVICE, 'https://thetvdb.com/movies/heat');

        self::assertTrue($found->isSuccess(), $found->getMessage());
        self::assertSame([], $found->getValue());
        self::assertSame([], $this->provider->searched);
    }

    public function testRematchByNameSearchesTheGivenNameAndYear(): void
    {
        $this->provider->searchAnswers['movie|Heat|1986'] = [new MetadataProviderCandidate('1', MediaKind::Movie, 'Heat', 'Heat', 1986, 'en')];
        $this->provider->titles['movie:1'] = FakeMetadataProviderTitles::title('1', MediaKind::Movie, 'Heat', 'en', 1986);

        $found = $this->decisions()->search(1, self::SERVICE, 'Heat (1986)');

        self::assertTrue($found->isSuccess(), $found->getMessage());
        self::assertContains('movie|Heat|1986', $this->provider->searched);
        self::assertSame(['1'], array_map(static fn($candidate): string => $candidate->providerId, $found->getValue()));
        self::assertSame(['movie:1'], $this->provider->episodeLengthRequests, 'A candidate of a search is read with the lengths of its episodes too.');
        self::assertSame(['movie:1'], $this->provider->fetched);
    }

    public function testRematchByAnIdTheProviderDidNotAnswerForIsAFailureAndNotAnEmptyList(): void
    {
        $this->provider->failures['movie:949'] = MetadataProviderFailure::Unreachable;

        $found = $this->decisions()->search(1, self::SERVICE, '949');

        self::assertTrue($found->isFailure(), 'An empty list would read as: the provider holds no such title.');
        self::assertFalse($found->isInvalidArgumentFailure());
        self::assertStringContainsString('No answer arrived from', $found->getMessage());
        self::assertSame(MetadataProviderFailure::Unreachable, $found->getFailureReason(), 'Metadata Matches says under Confirm which provider did not answer.');
    }

    public function testRematchByAnIdTheProviderHoldsNothingUnderFindsNothing(): void
    {
        $found = $this->decisions()->search(1, self::SERVICE, '949');

        self::assertTrue($found->isSuccess(), $found->getMessage());
        self::assertSame([], $found->getValue());
    }

    public function testRematchByANameTheProviderDidNotAnswerForIsAFailureAndNotAnEmptyList(): void
    {
        $this->provider->searchFailures['movie|Heat|1995'] = MetadataProviderFailure::RateLimited;

        $found = $this->decisions()->search(1, self::SERVICE, '');

        self::assertTrue($found->isFailure(), 'An empty list would read as: nothing found.');
        self::assertFalse($found->isInvalidArgumentFailure());
        self::assertStringContainsString('too many requests', $found->getMessage());
        self::assertSame(MetadataProviderFailure::RateLimited, $found->getFailureReason());
    }

    public function testRematchWhoseCandidatesDetailsGotNoAnswerIsAFailure(): void
    {
        $this->provider->searchAnswers['movie|Heat|1995'] = [new MetadataProviderCandidate('949', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en')];
        $this->provider->failures['movie:949'] = MetadataProviderFailure::Unreachable;

        $found = $this->decisions()->search(1, self::SERVICE, '');

        self::assertTrue($found->isFailure());
    }

    public function testRematchWithNoQuerySearchesTheFolder(): void
    {
        $found = $this->decisions()->search(1, self::SERVICE, '');

        self::assertTrue($found->isSuccess(), $found->getMessage());
        self::assertContains('movie|Heat|1995', $this->provider->searched);
    }

    #[DataProvider('queries')]
    public function testAQueryIsAnIdAnAddressOrAName(string $query, ?string $id, bool $address): void
    {
        self::assertSame($id, MetadataProviderMatchDecisions::bareId($query));
        self::assertSame($address, MetadataProviderMatchDecisions::isAddress($query));
    }

    /** @return iterable<string, array{string, ?string, bool}> */
    public static function queries(): iterable
    {
        yield 'bare id' => [' 949 ', '949', false];
        yield 'zero' => ['0', null, false];
        yield 'tmdb movie' => ['https://www.themoviedb.org/movie/949-heat', null, true];
        yield 'tmdb series without a scheme' => ['themoviedb.org/tv/2316', null, true];
        yield 'tvdb slug' => ['https://thetvdb.com/series/black-rider', null, true];
        yield 'name' => ['Heat 1995', null, false];
        yield 'name with a dot' => ['Mr. Robot (2015)', null, false];
        yield 'name with a slash' => ['Fate/Zero', null, false];
    }

    private function decisions(): MetadataProviderMatchDecisions
    {
        $handler = new ResultHandler($this->logger);
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnMap([
            ['metadata.provider_language', 'en-US'],
            ['metadata.certification_country', 'US'],
        ]);
        $connection = StubConnectionRegistry::connection(self::SERVICE);

        return new MetadataProviderMatchDecisions(
            new ProviderAvailability(StubConnectionRegistry::of([$connection])),
            new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(\App\Connections\Registry\ConnectionDataClearRepository::class)),
            new MetadataProviderTitlesRegistry([self::SERVICE => $this->provider]),
            new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory),
            $this->choices(),
            new MetadataProviderMatchRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderTitleRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory))),
            new PeopleRepository($this->main, $this->factory, $this->logger),
            new MatchEvidenceRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderMatcher(),
            $config,
            $handler,
        );
    }

    private function choices(): MetadataProviderTitleChoiceRepository
    {
        return new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory);
    }
}
