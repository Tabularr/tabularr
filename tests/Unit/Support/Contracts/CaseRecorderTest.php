<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Contracts;

use App\Core\Http\HttpClient;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Contracts\CaseRecorder;
use Tests\Support\Contracts\ContractFixture;
use Tests\Support\Contracts\ContractFixtureLibrary;
use Tests\Support\Contracts\FixtureNameAnonymizer;
use Tests\Support\Contracts\FixtureSampler;
use Tests\Support\Contracts\RecordingHttpClient;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\FakeCurlHttpClient;
use Tests\Support\Http\ScriptedTlsPolicy;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * {@see CaseRecorder} is the operator-facing half of the recorder, and the only place a
 * secret or a title can still reach a committed file. Its refusal path is tested as
 * carefully as its happy one.
 *
 * Every test here runs in dry-run mode except the pruning ones. What is under test is
 * what the recorder builds and whether it agrees to write it, not the file write itself.
 *
 * Cases are named from {@see ContractFixtureLibrary::EXPECTED_CASES}, so the fixtures
 * used here are real sonarr case names. A made-up one is refused.
 */
final class CaseRecorderTest extends TestCase
{
    use BuildsDestinationPolicy;

    use CreatesTemporaryDirectories;

    /** The throwaway product the pruning tests write real files under. */
    private const string SCRATCH_PRODUCT = 'contract-self-test';

    /** @var list<string> */
    private array $report = [];

    private ?RecordingHttpClient $http = null;

    /**
     * The fixture root the pruning tests write under, one per test.
     *
     * The committed root is shared by every suite running in this checkout, and two of them
     * pruning one directory delete each other's seeded file.
     */
    private ?string $scratchRoot = null;

    private function scratchRoot(): string
    {
        return $this->scratchRoot ??= $this->createTemporaryDirectory('contract-self-test');
    }

    /** A stale recording in the throwaway directory, for the prune to find. */
    private function seedScratchFixture(): string
    {
        $directory = ContractFixtureLibrary::directory(self::SCRATCH_PRODUCT, $this->scratchRoot());
        if (!is_dir($directory)) {
            self::assertTrue(mkdir($directory, 0o775, true));
        }
        $stale = ContractFixtureLibrary::path(self::SCRATCH_PRODUCT, 'files', $this->scratchRoot());
        file_put_contents($stale, '{}');

        return $stale;
    }

    /**
     *  The guarantee the whole tool rests on. Redaction is supposed to have removed every
     * secret; this is what happens when it did not. The case is refused, reported, and no
     * file is produced. A warning here would be a credential in the repository.
     */
    public function testAFixtureThatStillCarriesASecretIsRefusedRatherThanWritten(): void
    {
        // The secret is deliberately NOT in the substitution map, so redaction leaves it be
        // and only the leak check can catch it.
        $recorder = $this->recorder('{"apiKeyEcho":"s3cret-api-key"}', forbidden: ['s3cret-api-key']);

        $recorder->direct('tags', 'why', 'http://sonarr.fixture/api/v3/tag', []);
        $recorder->flush();

        self::assertSame([], $recorder->builtFixtures());
        self::assertSame(0, $recorder->written());
        self::assertSame(['sonarr/tags: REFUSED — s3cret-api-key survived redaction'], $recorder->failures());
        self::assertNotSame([], $this->report, 'The operator has to be told which case was dropped.');
    }

    /**
     * The same payload, with the secret in the substitution map: redaction removes it and
     * the leak check has nothing left to find.
     */
    public function testTheSameFixtureIsWrittenOnceRedactionActuallyRemovesTheSecret(): void
    {
        $recorder = $this->recorder(
            '{"apiKeyEcho":"s3cret-api-key"}',
            substitutions: ['s3cret-api-key' => '[redacted]'],
            forbidden: ['s3cret-api-key'],
        );

        $recorder->direct('tags', 'why', 'http://sonarr.fixture/api/v3/tag', []);
        $recorder->flush();

        self::assertSame([], $recorder->failures());
        self::assertCount(1, $recorder->builtFixtures());
        self::assertSame(['apiKeyEcho' => '[redacted]'], $recorder->builtFixtures()[0]->body);
    }

    /**
     *  The leak check normalizes both sides. Separator runs to a single `/`, then
     * lowercased. A raw byte comparison missed `Z:\Media` against a forbidden `Z:/Media`,
     * and missed any root that reached one product in a different case.
     */
    public function testTheLeakCheckSeesAWindowsPathThroughItsJsonEscapingAndItsCase(): void
    {
        $recorder = $this->recorder('{"path":"Z:\\\\MEDIA\\\\Movies\\\\a.mkv"}', forbidden: ['z:/media']);

        $recorder->direct('tags', 'why', 'http://sonarr.fixture/api/v3/tag', []);
        $recorder->flush();

        self::assertSame([], $recorder->builtFixtures());
        self::assertCount(1, $recorder->failures());
    }

    /**
     * A forbidden string too short to be a credential is not applied. Otherwise one stray
     * two-letter entry would refuse every case in the run.
     */
    public function testAnImplausiblyShortForbiddenStringDoesNotRefuseEverything(): void
    {
        $recorder = $this->recorder('{"label":"ab"}', forbidden: ['ab']);

        $recorder->direct('tags', 'why', 'http://sonarr.fixture/api/v3/tag', []);
        $recorder->flush();

        self::assertCount(1, $recorder->builtFixtures());
    }

    /**
     *  Names harvested from ANY case are substituted in EVERY case, which is why nothing
     * is written until the whole run has been staged. A title first seen in the last
     * recording has to be replaced in the first one too.
     */
    public function testANameHarvestedFromALaterCaseIsSubstitutedInAnEarlierOne(): void
    {
        $recorder = $this->recorder('{"title":"Some Long Title"}');

        $recorder->direct('tags', 'first', 'http://sonarr.fixture/api/v3/tag', []);
        $recorder->direct('files', 'second', 'http://sonarr.fixture/api/v3/episodefile?seriesId=1', []);
        $recorder->flush();

        self::assertCount(2, $recorder->builtFixtures());
        foreach ($recorder->builtFixtures() as $fixture) {
            self::assertStringNotContainsString('Some Long Title', (string) json_encode($fixture->toArray()));
        }
    }

    /**
     *  A name holding a regex metacharacter must not blow the leak check up.
     *
     * `AC/DC` is an ordinary artist name and `preg_quote()` leaves `/` alone unless it is
     * told the delimiter, which turned the check's alternation into a pattern with a
     * stray `/` and took down a whole recording run with "Unknown modifier".
     */
    public function testANameHoldingARegexMetacharacterDoesNotBreakTheLeakCheck(): void
    {
        $recorder = $this->recorder('{"title":"AC/DC Live (1992) [x265]"}');

        $recorder->direct('tags', 'why', 'http://sonarr.fixture/api/v3/tag', []);
        $recorder->flush();

        self::assertSame([], $recorder->failures());
        self::assertCount(1, $recorder->builtFixtures());
        self::assertStringNotContainsString(
            'AC/DC',
            (string) json_encode($recorder->builtFixtures()[0]->toArray()),
        );
    }

    /**
     * Version and time stamps reach every fixture staged after `version()` is called. They
     * are what makes a re-recording legible as "this product moved".
     */
    public function testEveryFixtureCarriesTheProductVersionAndTheRunTimestamp(): void
    {
        $recorder = $this->recorder('[]');
        $recorder->version('4.0.19.3007');

        $recorder->direct('tags', 'the tag list', 'http://sonarr.fixture/api/v3/tag', []);
        $recorder->flush();

        $fixture = $recorder->builtFixtures()[0] ?? null;
        self::assertNotNull($fixture);
        self::assertSame('4.0.19.3007', $fixture->productVersion);
        self::assertSame('2026-09-02T00:00:00+00:00', $fixture->recordedAt);
        self::assertSame('the tag list', $fixture->why);
        self::assertSame('sonarr', $fixture->product);
        self::assertSame('tags', $fixture->case);
        self::assertSame('GET http://sonarr.fixture/api/v3/tag', $fixture->requestKey());
    }

    /**
     *  A case name the manifest does not know is REFUSED, not written.
     *
     * The inventory test asserts both directions. Every expected case on disk, every file
     * on disk expected. So a recording under an undeclared name would fail there instead,
     * far from the run that produced it.
     */
    public function testACaseNameOutsideTheManifestIsRefused(): void
    {
        $recorder = $this->recorder('[]');

        $recorder->direct('not-a-declared-case', 'why', 'http://sonarr.fixture/api/v3/tag', []);
        $recorder->flush();

        self::assertSame([], $recorder->builtFixtures());
        self::assertCount(1, $recorder->failures());
        self::assertStringContainsString('EXPECTED_CASES', $recorder->failures()[0]);
    }

    /**
     *  Two cases at one URL produce ONE fixture, and the second one's rationale is folded
     * into it rather than dropped. Losing that `why` was the real cost of the silent skip
     * this replaced.
     */
    public function testASecondCaseAskingTheSameUrlFoldsItsRationaleIntoTheFirst(): void
    {
        $recorder = $this->recorder('[]');

        $recorder->direct('files', 'the file records', 'http://sonarr.fixture/api/v3/tag', []);
        $recorder->direct('tags', 'and the join it also serves', 'http://sonarr.fixture/api/v3/tag', []);
        $recorder->flush();

        self::assertCount(1, $recorder->builtFixtures());
        self::assertSame(1, $recorder->written());
        self::assertSame(1, $recorder->duplicates());
        self::assertSame(
            'the file records ALSO: and the join it also serves',
            $recorder->builtFixtures()[0]->why,
        );
    }

    /** A duplicate is not a failure, and must not make the recorder exit non-zero. */
    public function testADuplicateIsNotCountedAsAFailure(): void
    {
        $recorder = $this->recorder('[]');

        $recorder->direct('files', 'a', 'http://sonarr.fixture/api/v3/tag', []);
        $recorder->direct('tags', 'b', 'http://sonarr.fixture/api/v3/tag', []);
        $recorder->flush();

        self::assertSame([], $recorder->failures());
    }

    /**
     * A case whose client made several requests keeps ALL of them, suffixed. That is how a
     * retry gets recorded. Emby's album fetch answers zero items under a user context and
     * the client asks again without one.
     */
    public function testACaseThatMadeSeveralRequestsStagesOneFixturePerRequest(): void
    {
        $recorder = $this->recorder('{"Items":[]}', product: 'emby');
        $http = $this->http;
        self::assertNotNull($http);

        $recorder->viaClient('items-by-ids-albums', 'the retry', static function () use ($http): void {
            $http->get('http://emby.fixture/Items?Ids=1&UserId=u');
            $http->get('http://emby.fixture/Items?Ids=1');
        });
        $recorder->flush();

        self::assertSame(
            ['items-by-ids-albums', 'items-by-ids-albums-2'],
            array_map(static fn(ContractFixture $fixture): string => $fixture->case, $recorder->builtFixtures()),
        );
    }

    /**
     * A client that short-circuits. Refusing an argument, or answering from a cache.
     * makes no request, and a case with nothing recorded is a failure rather than a
     * silently absent file.
     */
    public function testACaseWhoseClientMadeNoRequestIsReportedAsAFailure(): void
    {
        $recorder = $this->recorder('[]');

        $recorder->viaClient('tags', 'why', static fn(): null => null);
        $recorder->flush();

        self::assertSame(['sonarr/tags: the client made no request'], $recorder->failures());
        self::assertSame([], $recorder->builtFixtures());
    }

    /**
     *  Discovery reads the RAW body: the recorder chains ids from one case into the next,
     * and reading the committed form would limit that chain to whatever the sampler kept.
     */
    public function testTheDiscoveryHelpersReadTheUntrimmedBody(): void
    {
        $recorder = $this->recorder('[{"id":11},{"id":22},{"id":33}]', maxListItems: 1);

        $recorder->direct('bulk-catalog', 'why', 'http://sonarr.fixture/api/v3/series', []);

        self::assertCount(3, $recorder->lastList(), 'Discovery sees all three; the committed fixture keeps one.');

        $recorder->flush();
        self::assertCount(1, (array) ($recorder->builtFixtures()[0]->body ?? []));
    }

    /**
     *  A provider-token FRAME is not a leak, even when a real name spells the same word.
     *
     * `imdb` is a genuine Lidarr `links[].name`, so it goes into the name map. And it also
     * sits inside every `{imdb-tt…}` token the anonymizer preserves on purpose. The leak
     * check compared raw values and refused thirteen fixtures in a live run for holding the
     * very thing they were told to keep. It now blanks the token frames before it looks.
     */
    public function testAProviderTokenFrameIsNotMistakenForASurvivingName(): void
    {
        // `imdb` reaches the name map the way it really does. As an artist's link name.
        // while `sceneName` carries a token whose frame spells the same four letters.
        $body = '{"sceneName":"A Show (2016) {imdb-tt0983213}",'
            . '"links":[{"name":"imdb","url":"https://ratings.example/title/tt0983213/"}]}';
        $recorder = $this->recorder($body);

        $recorder->viaClient(
            'tags',
            'why',
            fn(): mixed => $this->http?->get('http://sonarr.fixture/api/v3/tag'),
        );
        $recorder->flush();

        self::assertSame([], $recorder->failures(), 'The token frame is not a surviving name.');
        self::assertSame(1, $recorder->written());

        $fixture = $recorder->builtFixtures()[0] ?? null;
        self::assertNotNull($fixture);
        $scene = is_array($fixture->body) ? $fixture->body['sceneName'] ?? '' : '';
        self::assertIsString($scene);
        self::assertStringContainsString('{imdb-', $scene, 'The premise: the frame is kept.');
        self::assertStringNotContainsString('tt0983213', $scene, 'And the id inside it is not.');
    }

    /**
     *  The byte-capped fetch leaves the application log alone.
     *
     * Abandoning the transfer is the plan. CURL reports it as `Callback aborted`. And the
     * shared transport would otherwise write an ERROR line into the app's main log for
     * something that worked exactly as intended, once per *arr per run.
     *
     *  Asserted through a REAL transport with a spy logger, not by reading the option out
     * of a stubbed call. The first version of this test checked that
     * `log_failure => false` was passed, and passed happily for months while
     * `HttpClient::getToStream()`. The one method with a byte cap, and so the only one
     * that can produce a deliberate failure. Did not read the option at all. An assertion
     * about an argument is an assertion about an intention; this one is about the outcome.
     */
    public function testTheCappedFetchSilencesTheDeliberateAbort(): void
    {
        $logger = new SpyLogger();
        $transport = new FakeCurlHttpClient($logger, new ScriptedTlsPolicy(true), self::destinationPolicy());
        $transport->body = false;
        $transport->error = 'Callback aborted';

        $this->http = new RecordingHttpClient($transport);
        $recorder = $this->recorderOn($this->http);

        $recorder->direct('bulk-catalog', 'why', 'http://sonarr.fixture/api/v3/series', [], 2_097_152);

        self::assertSame(
            [],
            array_values(array_filter(
                $logger->entries,
                static fn(array $entry): bool => $entry['level'] === LogLevel::Error,
            )),
            'The abort is deliberate and must not reach the log as a failure.',
        );
    }

    /**
     * A per-case sampler overrides the run's default. The Fields= pages need a wider
     * sample than the rest so "delivered" is measured rather than drawn.
     */
    public function testAPerCaseSamplerOverridesTheRunDefault(): void
    {
        $recorder = $this->recorder('[{"id":1},{"id":2},{"id":3},{"id":4}]', maxListItems: 1);
        $http = $this->http;
        self::assertNotNull($http);

        $recorder->viaClient(
            'tags',
            'why',
            static fn(): array => $http->get('http://sonarr.fixture/api/v3/tag'),
            new FixtureSampler(maxListItems: 3),
        );
        $recorder->flush();

        self::assertCount(3, (array) ($recorder->builtFixtures()[0]->body ?? []));
    }

    /**
     * A Plex body is unwrapped from its MediaContainer on the way, so a caller names only
     * the child it wants.
     */
    public function testAPlexBodyIsUnwrappedFromItsMediaContainerForDiscovery(): void
    {
        $recorder = $this->recorder('{"MediaContainer":{"Directory":[{"key":"11","type":"movie"}]}}', product: 'plex');

        $recorder->direct('sections', 'why', 'http://plex.fixture/library/sections', []);

        self::assertSame([['key' => '11', 'type' => 'movie']], $recorder->lastList('Directory'));
    }

    public function testDiscoveryOnAKeyTheBodyDoesNotHaveYieldsAnEmptyList(): void
    {
        $recorder = $this->recorder('{"MediaContainer":{"size":0}}', product: 'plex');

        $recorder->direct('sections', 'why', 'http://plex.fixture/library/sections', []);

        self::assertSame([], $recorder->lastList('Directory'));
    }

    /**
     *  A recording this run did not produce is deleted, so a case dropped from the
     * manifest does not sit on disk forever being replayed by nobody.
     *
     * These three write into a THROWAWAY product directory rather than a real one. That is
     * not fastidiousness: an earlier draft pointed them at `sonarr` and the prune deleted
     * six committed recordings on its first run. The directory sits under a temporary root
     * of this test's own, because two suites in one checkout sharing it pruned each other's
     * seeded file.
     */
    public function testPruningRemovesAFileThisRunDidNotWrite(): void
    {
        $stale = $this->seedScratchFixture();

        $recorder = $this->recorder('[]', product: self::SCRATCH_PRODUCT, dryRun: false);
        $recorder->direct('tags', 'why', 'http://scratch.fixture/tag', []);
        $recorder->flush();

        self::assertSame(['files'], $recorder->prune());
        self::assertFileDoesNotExist($stale);
        self::assertFileExists(ContractFixtureLibrary::path(self::SCRATCH_PRODUCT, 'tags', $this->scratchRoot()));
        self::assertDirectoryDoesNotExist(ContractFixtureLibrary::directory(self::SCRATCH_PRODUCT));
    }

    /** A dry run reconciles against nothing, so it must never delete. */
    public function testADryRunNeverPrunes(): void
    {
        $stale = $this->seedScratchFixture();

        $recorder = $this->recorder('[]', product: self::SCRATCH_PRODUCT);
        $recorder->direct('tags', 'why', 'http://scratch.fixture/tag', []);
        $recorder->flush();

        self::assertSame([], $recorder->prune());
        self::assertFileExists($stale);
    }

    /**
     *  And a run with a failure must never prune either: "this run did not write it"
     * there means "could not", not "no longer wanted".
     */
    public function testARunWithAFailureNeverPrunes(): void
    {
        $stale = $this->seedScratchFixture();

        $recorder = $this->recorder('[]', product: self::SCRATCH_PRODUCT, dryRun: false);
        $recorder->viaClient('tags', 'why', static fn(): null => null);
        $recorder->flush();

        self::assertNotSame([], $recorder->failures());
        self::assertSame([], $recorder->prune());
        self::assertFileExists($stale);
    }

    /**
     * A run narrowed to some cases sends nothing for the others and deletes none of their files,
     * because they were left out on purpose rather than lost.
     */
    public function testARunNarrowedToSomeCasesRecordsOnlyThoseAndNeverPrunes(): void
    {
        $stale = $this->seedScratchFixture();

        $recorder = $this->recorder('[]', product: self::SCRATCH_PRODUCT, dryRun: false, onlyCases: ['tags']);
        $recorder->direct('tags', 'why', 'http://scratch.fixture/tag', []);
        $recorder->viaClient('files', 'why', static fn(): null => self::fail('A case the run leaves out asks nothing.'));
        $recorder->flush();

        self::assertSame([], $recorder->failures());
        self::assertSame(1, $recorder->written());
        self::assertSame([], $recorder->prune());
        self::assertFileExists($stale);
    }

    //  Harness

    /**
     * @param array<string, string> $substitutions
     * @param list<string>          $forbidden
     * @param list<string>          $onlyCases
     */
    private function recorder(
        string $body,
        array  $substitutions = [],
        array  $forbidden = [],
        int    $maxListItems = 3,
        string $product = 'sonarr',
        bool   $dryRun = true,
        array  $onlyCases = [],
    ): CaseRecorder {
        $inner = self::createStub(HttpClient::class);
        $inner->method('request')->willReturn([
            'ok' => true,
            'status' => 200,
            'body' => $body,
            'error' => null,
            'content_type' => 'application/json',
            'headers' => [],
        ]);

        $this->http = new RecordingHttpClient($inner);

        return $this->recorderOn($this->http, $substitutions, $forbidden, $maxListItems, $product, $dryRun, $onlyCases);
    }

    /**
     * @param array<string, string> $substitutions
     * @param list<string>          $forbidden
     * @param list<string>          $onlyCases
     */
    private function recorderOn(
        RecordingHttpClient $http,
        array               $substitutions = [],
        array               $forbidden = [],
        int                 $maxListItems = 3,
        string              $product = 'sonarr',
        bool                $dryRun = true,
        array               $onlyCases = [],
    ): CaseRecorder {
        return new CaseRecorder(
            $product,
            $http,
            $substitutions,
            [],
            new FixtureSampler($maxListItems),
            '2026-09-02T00:00:00+00:00',
            $forbidden,
            $dryRun,
            new FixtureNameAnonymizer([]),
            function (string $line): void {
                $this->report[] = $line;
            },
            $this->scratchRoot(),
            $onlyCases,
        );
    }
}
