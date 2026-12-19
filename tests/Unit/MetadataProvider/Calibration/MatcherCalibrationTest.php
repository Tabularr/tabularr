<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Calibration;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Merge\MetadataSourcePrecedence;
use App\MetadataProvider\Calibration\CalibrationAnswerKey;
use App\MetadataProvider\Calibration\CalibrationAnswerRepository;
use App\MetadataProvider\Calibration\CalibrationLevel;
use App\MetadataProvider\Calibration\CalibrationOptions;
use App\MetadataProvider\Calibration\CalibrationOutcome;
use App\MetadataProvider\Calibration\CalibrationResult;
use App\MetadataProvider\Calibration\CalibrationRun;
use App\MetadataProvider\Calibration\CalibrationRunRepository;
use App\MetadataProvider\Calibration\CalibrationTitleRepository;
use App\MetadataProvider\Calibration\MatcherCalibration;
use App\MetadataProvider\Calibration\NameStyle;
use App\MetadataProvider\Matching\MetadataProviderMatcher;
use App\MetadataProvider\MetadataProviderAnchors;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\MetadataProviderCandidate;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Repositories\MatchEvidenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;
use Tests\Support\StubConnectionRegistry;

/**
 * A matcher calibration over a real schema: the ids it hides, the answer key that grades it,
 * the record a rescore answers from, and the library tables it leaves alone.
 */
final class MatcherCalibrationTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-14 12:00:00';

    private FakeMetadataProviderTitles $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::matcherCalibrationStatements() as $sql) {
            $this->exec($sql);
        }
        $this->provider = new FakeMetadataProviderTitles();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (3, 'tmdb-3', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'tv', 'TV'), (2, 'movies', 'Movies')");
        $this->exec("INSERT INTO library_paths (id, library_id, path, media_type) VALUES (1, 1, '/tv', 'series'), (2, 2, '/movies', 'movie')");

        $this->title(1, '/tv/Show (2020) {tvdb-100}', 'series');
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, tmdb_id, tvdb_id, created_at, updated_at) VALUES (1, 1, 'sonarr', 10, 100, '" . self::NOW . "', '" . self::NOW . "')");
        $this->title(2, '/movies/Film (2019) {tmdb-20}', 'movie');

        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show', 'en', 2020);
        $this->provider->titles['movie:20'] = FakeMetadataProviderTitles::title('20', MediaKind::Movie, 'Film', 'en', 2019);
        $this->provider->searchAnswers[FakeMetadataProviderTitles::searchKey(MediaKind::Series, 'Show', 2020)] = [new MetadataProviderCandidate('10', MediaKind::Series, 'Show', 'Show', 2020, 'en')];
        $this->provider->searchAnswers[FakeMetadataProviderTitles::searchKey(MediaKind::Movie, 'Film', 2019)] = [
            new MetadataProviderCandidate('20', MediaKind::Movie, 'Film', 'Film', 2019, 'en'),
            new MetadataProviderCandidate('21', MediaKind::Movie, 'Film', 'Film', 1960, 'en'),
        ];
    }

    public function testFullLevelSearchesEveryTitleGradesItAndWritesNothingToTheLibrary(): void
    {
        $run = $this->calibrate(CalibrationLevel::Full);

        self::assertSame(CalibrationRun::FINISHED, $run->state);
        self::assertSame(2, $run->titles);
        self::assertSame([1 => 'accepted_right', 2 => 'accepted_right'], $this->outcomes($run->id));
        self::assertContains(FakeMetadataProviderTitles::searchKey(MediaKind::Series, 'Show', 2020), $this->provider->searched, 'A title Sonarr names is searched for at Full level.');
        self::assertSame([], $this->rows('SELECT * FROM metadataprovider_titles'), 'A calibration writes no provider row.');
        self::assertSame([], $this->rows('SELECT * FROM metadataprovider_title_choices'), 'A calibration writes no match.');
    }

    public function testFolderLevelHidesTheFolderTokenFromTheAnchorsButLetsTheSourcesAnswer(): void
    {
        $run = $this->calibrate(CalibrationLevel::Folder);

        self::assertSame([1 => 'source_right', 2 => 'accepted_right'], $this->outcomes($run->id));
        self::assertSame([FakeMetadataProviderTitles::searchKey(MediaKind::Movie, 'Film', 2019)], $this->provider->searched, 'Only the title no source names reaches the matcher.');
        self::assertSame([], $this->rows('SELECT * FROM metadataprovider_titles'));
    }

    public function testARescoreAnswersFromTheRecordAloneAndCountsWhatIsMissing(): void
    {
        $run = $this->calibrate(CalibrationLevel::Full);
        $this->provider->searched = [];
        $this->provider->fetched = [];
        $this->exec("DELETE FROM runtime.metadataprovider_calibration_answers WHERE request_key LIKE 'search-adult|series|%'");

        $result = $this->service()->rescore($run->id, static fn(int $done, int $total): bool => true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $this->provider->searched, 'A rescore sends no request.');
        self::assertSame([], $this->provider->fetched);
        self::assertSame(1, $result->getValue()->missing);
        self::assertSame([1 => 'unanswered', 2 => 'accepted_right'], $this->outcomes($run->id));
    }

    public function testARescoreReadsADetailTheRecordLacksSoItGradesAsALiveMatchDoes(): void
    {
        $run = $this->calibrate(CalibrationLevel::Full);
        self::assertSame('accepted_right', $this->outcomes($run->id)[2] ?? '', 'The live matcher accepts the film on its details.');
        // A run recorded before the matcher read a detail it reads now lacks that answer.
        $this->exec("DELETE FROM runtime.metadataprovider_calibration_answers WHERE request_key LIKE 'title|movie|%|20'");
        $this->provider->searched = [];
        $this->provider->fetched = [];

        $result = $this->service()->rescore($run->id, static fn(int $done, int $total): bool => true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('accepted_right', $this->outcomes($run->id)[2] ?? '', 'The rescore grades the film as the live matcher does.');
        self::assertSame(['movie:20'], $this->provider->fetched, 'Only the detail the record lacked is asked for.');
        self::assertSame([], $this->provider->searched, 'A rescore still sends no search.');
        self::assertCount(1, $this->rows("SELECT 1 FROM runtime.metadataprovider_calibration_answers WHERE request_key LIKE 'title|movie|%|20'"), 'The answer is recorded for the next rescore.');
    }

    public function testTwoIdsInTheProvidersOwnSchemeAreSetAside(): void
    {
        $this->exec("UPDATE media_titles SET title_path = '/tv/Show (2020) {tvdb-100} {tmdb-11}' WHERE id = 1");

        $run = $this->calibrate(CalibrationLevel::Full);

        self::assertSame('set_aside', $this->outcomes($run->id)[1] ?? '');
    }

    public function testTwoIdsInAnotherSchemeLeaveATruthInTheProvidersOwnStanding(): void
    {
        $this->exec('UPDATE mediamanager_titles SET tvdb_id = 999 WHERE media_title_id = 1');

        $run = $this->calibrate(CalibrationLevel::Full);

        self::assertSame('accepted_right', $this->outcomes($run->id)[1] ?? '');
    }

    public function testTwoIdsInTheSchemeATruthIsConvertedFromAreSetAside(): void
    {
        $this->exec('UPDATE mediamanager_titles SET tmdb_id = NULL, tvdb_id = 999 WHERE media_title_id = 1');
        $this->provider->conversions['series:tvdb:999'] = '10';

        $run = $this->calibrate(CalibrationLevel::Full);

        self::assertSame('set_aside', $this->outcomes($run->id)[1] ?? '');
    }

    public function testAProviderThatNoLongerHoldsTheKeysIdGradesAnyAcceptAsMaybeRight(): void
    {
        unset($this->provider->titles['movie:20']);
        $this->provider->searchAnswers[FakeMetadataProviderTitles::searchKey(MediaKind::Movie, 'Film', 2019)] = [new MetadataProviderCandidate('22', MediaKind::Movie, 'Film', 'Film', 2019, 'en')];

        $run = $this->calibrate(CalibrationLevel::Full);

        self::assertSame('accepted_maybe_right', $this->outcomes($run->id)[2] ?? '');
    }

    public function testAnotherRecordLinkedToTheTitlesImdbIdIsADuplicateAndKeepsItsLinks(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'radarr-2', 'Radarr', 'radarr')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, tmdb_id, imdb_id, created_at, updated_at) VALUES (2, 2, 'radarr', 20, 'tt20', '" . self::NOW . "', '" . self::NOW . "')");
        $this->provider->titles['movie:22'] = new MetadataProviderTitle('22', MediaKind::Movie, 'Film', 'Film', 2019, 'en', externalIds: ['tmdb' => '22', 'imdb' => 'tt20']);
        $this->provider->searchAnswers[FakeMetadataProviderTitles::searchKey(MediaKind::Movie, 'Film', 2019)] = [new MetadataProviderCandidate('22', MediaKind::Movie, 'Film', 'Film', 2019, 'en')];

        $run = $this->calibrate(CalibrationLevel::Full);

        self::assertSame('accepted_duplicate', $this->outcomes($run->id)[2] ?? '');
        $stored = $this->rows('SELECT * FROM runtime.metadataprovider_calibration_results WHERE run_id = ' . $run->id . ' AND media_title_id = 2')[0] ?? [];
        self::assertSame(['tmdb' => '22', 'imdb' => 'tt20'], CalibrationResult::fromRow($stored)->candidates[0]['ids']);
    }

    public function testABareRecordReadBackFromItsRowGradesAsItWasGraded(): void
    {
        $this->provider->titles['movie:20'] = FakeMetadataProviderTitles::title('20', MediaKind::Movie, 'Film', 'en', null);
        $this->provider->titles['movie:22'] = FakeMetadataProviderTitles::title('22', MediaKind::Movie, 'Film', 'en', 2019);
        $this->provider->searchAnswers[FakeMetadataProviderTitles::searchKey(MediaKind::Movie, 'Film', 2019)] = [new MetadataProviderCandidate('22', MediaKind::Movie, 'Film', 'Film', 2019, 'en')];

        $run = $this->calibrate(CalibrationLevel::Full);

        $stored = CalibrationResult::fromRow($this->rows('SELECT * FROM runtime.metadataprovider_calibration_results WHERE run_id = ' . $run->id . ' AND media_title_id = 2')[0] ?? []);
        self::assertSame(CalibrationOutcome::AcceptedDuplicate, $stored->outcome);
        self::assertTrue($stored->candidates[0]['detailed']);
        self::assertSame($stored->outcome, $stored->outcomeAt(SettingsRegistry::METADATA_PROVIDER_MATCH_ACCEPT_SCORE, SettingsRegistry::METADATA_PROVIDER_MATCH_MARGIN));
    }

    /** A provider whose connection only lacks its key is named rather than called not enabled. */
    public function testAProviderConnectionWithNoApiKeyIsNamed(): void
    {
        $options = new CalibrationOptions('', CalibrationLevel::Full, [NameStyle::AsNamed], CalibrationOptions::SCOPE_ALL, 0, 'test');

        $result = $this->service(apiKey: '')->run($options, null, static fn(int $done, int $total): bool => true);

        self::assertTrue($result->isFailure());
        self::assertSame('Nothing to calibrate against, because the connection "TMDB" has no API key.', $result->getMessage());
    }

    private function calibrate(CalibrationLevel $level): CalibrationRun
    {
        $options = new CalibrationOptions('', $level, [NameStyle::AsNamed], CalibrationOptions::SCOPE_ALL, 0, 'test');
        $result = $this->service()->run($options, null, static fn(int $done, int $total): bool => true);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @return array<int, string> */
    private function outcomes(int $runId): array
    {
        $out = [];
        foreach ($this->rows('SELECT media_title_id, outcome FROM runtime.metadataprovider_calibration_results WHERE run_id = ' . $runId . ' ORDER BY media_title_id') as $row) {
            $out[RowCast::int($row['media_title_id'] ?? null)] = RowCast::string($row['outcome'] ?? null);
        }

        return $out;
    }

    private function service(string $apiKey = 'test-key'): MatcherCalibration
    {
        $handler = new ResultHandler($this->logger);
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnMap([
            ['metadata.provider_language', 'en-US'],
            ['metadata.certification_country', 'US'],
        ]);
        $connection = new Connection('tmdb-3', 'TMDB', FakeMetadataProviderTitles::TYPE, true, '', 443, true, '', $apiKey, '');

        return new MatcherCalibration(
            new MetadataProviderTitlesRegistry([FakeMetadataProviderTitles::TYPE => $this->provider]),
            StubConnectionRegistry::of([$connection])->providers(),
            new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory),
            new MetadataSourcePrecedence($settings, $handler),
            new MetadataProviderAnchors($handler),
            new MetadataProviderMatcher(),
            new CalibrationAnswerKey($handler),
            new CalibrationTitleRepository($this->main, $this->logger, $this->factory, new MatchEvidenceRepository($this->main, $this->logger, $this->factory)),
            new CalibrationAnswerRepository($this->main, $this->logger, $this->factory),
            new CalibrationRunRepository($this->main, $this->logger, $this->factory),
            $config,
            $handler,
            $this->logger,
        );
    }

    private function title(int $id, string $path, string $kind): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '{$path}', '{$kind}', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, {$id}, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, 1, '{$path}/a.mkv', 'a.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
    }
}
