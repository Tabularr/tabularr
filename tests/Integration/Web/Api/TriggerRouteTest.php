<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Api;

use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Auth\LoginAttemptRepository;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Model\MountMap;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MediaManager\MediaManagerWebhookReaders;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Triggers\TriggerOutcome;
use App\Tasks\Triggers\TriggerReceipt;
use App\Tasks\Triggers\TriggerReceiptRepository;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\Triggers\TriggerTargetFile;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Api\ApiAuthGuard;
use App\Web\Api\CallerPathTranslator;
use App\Web\Controllers\TriggerHookController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Routing\Router;
use App\Web\Routing\RouteTable;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\LoginRateLimiter;
use App\Web\Security\PublicRouteRegistry;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\Support\Bazarr\BazarrWebhookStandIn;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Connections\FakeMediaManagerWebhookReader;
use Tests\Support\Connections\WebhookReadersFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\TaskKeys;

/**
 * Triggers over the routing table they are registered in, with real token authentication
 * and real `triggers` and `trigger_receipts` rows.
 *
 * The controller suite stubs the guard and the repositories, so it proves what each source
 * does once a caller is in. This proves who gets in and what each request leaves behind.
 * {@see RouteTable::register()} builds the table, {@see ApiAuthGuard} authenticates against
 * real `api_tokens` rows, and {@see TriggerRepository} reads the trigger. The task lifecycle
 * is the one double, because launching a task is not what is under test.
 */
#[AllowMockObjectsWithoutExpectations]
final class TriggerRouteTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use \Tests\Support\ProvidesDefaultExtensionGroups;
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    private const string CLIENT_IP = '203.0.113.11';

    private SqliteConnection $db;
    private Router $router;
    private ApiTokenRepository $tokens;
    private TaskPresetRepository $presets;
    private TriggerRepository $triggers;
    private TriggerReceiptRepository $receipts;
    /** @var TaskLifecycleService&MockObject */
    private TaskLifecycleService $lifecycle;
    /** @var list<array{type: EventType, message: string}> */
    private array $events = [];

    /** @var list<string> the warnings logged, which become Events rows */
    private array $warnings = [];

    protected function setUp(): void
    {
        // AuthPolicyFactory is final and reads the server parameters, so the address the
        // throttle counts is set here rather than handed to a double.
        $_SERVER['REMOTE_ADDR'] = self::CLIENT_IP;
        $this->build(WebhookReadersFactory::create());
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        $this->db->close();
    }

    /** The schema, the repositories, the real guard and the route table, over these readers. */
    private function build(MediaManagerWebhookReaders $readers): void
    {
        $this->warnings = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message): void {
            $this->warnings[] = $message;
        });
        $resultHandler = new ResultHandler($logger);
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        (new RuntimeSchema())->ensure($this->db);
        $runners = new SqliteRunnerFactory();

        $registry = new TaskRegistry();
        $presets = $this->presets = new TaskPresetRepository($mainDatabase, $runners, $logger, $resultHandler, $registry);
        $this->tokens = new ApiTokenRepository($mainDatabase, $logger, $runners);
        $this->receipts = new TriggerReceiptRepository($mainDatabase, $runners, $logger);
        $this->triggers = new TriggerRepository($mainDatabase, $runners, $logger, $resultHandler, $registry, $presets, $this->tokens, $readers, $this->receipts);
        $guard = new ApiAuthGuard(
            new ApiTokenService($this->tokens, $resultHandler, $logger),
            $resultHandler,
            new LoginRateLimiter(new LoginAttemptRepository($mainDatabase, $logger, $runners), $resultHandler, $logger),
            new AuthPolicyFactory(self::createStub(Config::class)),
            new \App\Web\Security\ApiTokenFingerprint($this->createTemporaryDirectory('token-fingerprint') . '/' . \App\Web\Security\ApiTokenFingerprint::KEY_FILE),
            $logger,
        );
        $this->lifecycle = $this->createMock(TaskLifecycleService::class);
        $mountMapConfig = self::createStub(Config::class);
        $mountMapConfig->method('getMountMap')->willReturn(new MountMap([]));
        $this->events = [];
        $recorder = self::createStub(EventRecorder::class);
        $recorder->method('record')->willReturnCallback(function (EventType $type, string $message): void {
            $this->events[] = ['type' => $type, 'message' => $message];
        });

        $this->router = $this->realRoutingTable(new TriggerHookController(
            $guard,
            $this->lifecycle,
            $registry,
            $presets,
            $resultHandler,
            new CallerPathTranslator(new MountMapResolver($mountMapConfig, $logger), new \App\Core\Utils\ResultHandler($logger)),
            $logger,
            $recorder,
            $readers,
            self::createStub(\App\Tasks\System\CleanUpAfterUpgradesLauncher::class),
            $this->triggers,
            $this->receipts,
            new TriggerTargetFile($registry, $presets, RunOptionsFactory::with([]), $this->extensionGroups(), $resultHandler),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            self::createStub(\App\MediaManager\OwedReadReopener::class),
            new \App\Tasks\System\MediaManagerRescanLauncher(
                self::createStub(\App\Tasks\Execution\TaskHandler::class),
                $registry,
                new \App\Library\FileUse\FileUseInspector([]),
                $mountMapConfig,
                $logger,
                (new \Tests\Support\Tasks\RescanHoldsFactory())->repository,
                $resultHandler,
            ),
            new \App\Web\Setup\AddressCheckCode(sys_get_temp_dir() . '/tabularr-check-' . bin2hex(random_bytes(6)) . '.key'),
            \Tests\Support\Web\TriggerCallerReaderFactory::create(self::createStub(Config::class)),
            self::createStub(\App\Tasks\SubtitleChecks\BazarrSubtitleArrivals::class),
            self::createStub(\App\Web\Services\NewSubtitlesPage::class),
        ));
    }

    /**
     * The route table, driven against a bare router, with the real hook controller
     * in place and every other controller uninitialized. The paths are asserted against the
     * table rather than restated, so this suite cannot go on testing a URL the app no longer
     * serves.
     */
    private function realRoutingTable(TriggerHookController $controller): Router
    {
        $router = new Router();
        $register = new ReflectionMethod(RouteTable::class, 'register');
        $arguments = [];
        foreach ($register->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                self::fail('RouteTable::register() gained a non-class parameter this test cannot supply.');
            }
            $name = $type->getName();
            self::assertTrue(class_exists($name), 'RouteTable::register() asked for an unknown class: ' . $name);
            $arguments[] = match ($name) {
                Router::class => $router,
                TriggerHookController::class => $controller,
                default => (new \ReflectionClass($name))->newInstanceWithoutConstructor(),
            };
        }
        $register->invokeArgs(null, $arguments);

        return $router;
    }

    /** @param list<string> $scopes */
    private function mintToken(string $token, array $scopes = [ApiTokenService::SCOPE_TRIGGERS_FIRE], ?string $expiresAt = null): int
    {
        return self::assertSucceeded($this->tokens->create('Caller', $token, $scopes, [], $expiresAt));
    }

    /** A trigger bound to a fresh token holding `triggers:fire`. */
    private function trigger(string $source, string $taskKey, string $token, bool $enabled = true): int
    {
        $presetIds = $taskKey === TaskKeys::of(AddReleaseGroupTags::class)
            ? [self::assertSucceeded($this->presets->createPreset('Locking ' . $token, $taskKey, '', ['release_groups' => ['Netflix']]))]
            : [];
        return self::assertSucceeded($this->triggers->create(ucfirst($source) . ' ' . $token, $source, $taskKey, $presetIds, $this->mintToken($token), $enabled));
    }

    /** The hook path of the trigger with this row id, which names its uid. */
    private function hook(int $id): string
    {
        return '/hooks/triggers/' . self::assertSucceeded($this->triggers->getById($id))->uid;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $body
     */
    private function dispatch(string $method, string $path, array $query = [], array $headers = [], array $body = []): Response
    {
        $response = $this->router->dispatch(new Request($method, $path, $query, $headers, $body));
        self::assertNotNull($response, 'No route matched ' . $method . ' ' . $path);

        return $response;
    }

    /** @return list<string> */
    private function outcomes(int $triggerId): array
    {
        return array_map(static fn(TriggerReceipt $r): string => $r->outcome->value, self::assertSucceeded($this->receipts->listForTrigger($triggerId)));
    }

    /**
     * The trigger's refusal, as Activity lists it, and proof that it wrote no receipt.
     *
     * @return list<?string> the reasons Activity lists
     */
    private function refusalReasons(int $triggerId): array
    {
        $receipts = self::assertSucceeded($this->receipts->listForTrigger($triggerId));
        self::assertSame([0], array_map(static fn(TriggerReceipt $r): int => $r->id, $receipts), 'a refusal is not a receipt row');

        return array_map(static fn(TriggerReceipt $r): ?string => $r->outcome === TriggerOutcome::Rejected ? $r->reason : null, $receipts);
    }

    public function testTheHookRoutesAreRegisteredAndTheOldOnesAreGone(): void
    {
        $routes = array_map(static fn(array $route): string => $route['method'] . ' ' . $route['path'], $this->router->registeredRoutes());

        self::assertContains('POST /hooks/triggers/{uid}', $routes);
        self::assertContains('GET /hooks/triggers/{uid}', $routes);
        self::assertContains('POST /hooks/triggers/{uid}/{name}', $routes);
        self::assertContains('GET /hooks/triggers/{uid}/{name}', $routes);
        self::assertContains('GET /hooks/stats', $routes);
        self::assertNotContains('POST /api/v1/triggers/{id}', $routes);
        self::assertNotContains('GET /api/v1/stats', $routes);
        self::assertNotContains('POST /api/v1/hooks/{arr}/tasks/{task_key}', $routes);
    }

    /**
     * Each source's app sends its own request shape, and each fires its own trigger.
     *
     * @return iterable<string, array{string, string, array<string, mixed>, array<string, mixed>, array<string, mixed>}>
     */
    public static function everySource(): iterable
    {
        $download = static fn(string $key, string $path): array => ['eventType' => 'Download', $key => ['path' => $path]];
        yield 'sonarr with the Username and Password the wizard names' => ['sonarr', 'POST', [], ['Authorization' => 'Basic %basic%'], $download('episodeFile', '/media/Show/S01E02.mkv')];
        yield 'radarr with a Bearer header' => ['radarr', 'POST', [], ['Authorization' => 'Bearer %token%'], $download('movieFile', '/media/Movie/Movie.mkv')];
        yield 'lidarr' => ['lidarr', 'POST', [], ['Authorization' => 'Basic %basic%'], ['eventType' => 'Download', 'trackFiles' => [['path' => '/media/Music/01.flac']]]];
        yield 'bazarr with Basic credentials' => ['bazarr', 'GET', ['path' => '/media/Movie'], ['Authorization' => 'Basic %basic%'], []];
        yield 'a script with a JSON array' => ['script', 'POST', [], ['Authorization' => 'Bearer %token%'], ['targetPaths' => ['/media/Movie/Movie.en.srt']]];
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $body
     */
    #[DataProvider('everySource')]
    public function testEverySourceFiresItsTrigger(string $source, string $method, array $query, array $headers, array $body): void
    {
        $token = 'tbr_route_' . $source;
        $id = $this->trigger($source, TaskKeys::of(CleanSubtitleFiles::class), $token);
        $fill = static fn(mixed $value): mixed => is_string($value)
            ? str_replace(['%token%', '%basic%'], [$token, base64_encode('token:' . $token)], $value)
            : $value;
        $launched = static fn(array $input): bool => $input['task_key'] === TaskKeys::of(CleanSubtitleFiles::class) && $input['trigger_source'] === $source;
        $answer = Result::successWithArray(['job_id' => 71, 'status' => 'queued']);
        if ($source === 'bazarr') {
            $this->lifecycle->expects(self::once())->method('launchDelayed')->with(self::callback($launched), SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS)->willReturn($answer);
        } else {
            $this->lifecycle->expects(self::once())->method('launch')->with(self::callback($launched))->willReturn($answer);
        }

        $response = $this->dispatch($method, $this->hook($id), array_map($fill, $query), array_map($fill, $headers), $body);

        self::assertSame($source === 'bazarr' ? 200 : 202, $response->getStatusCode());
        self::assertSame(['queued'], $this->outcomes($id));
        self::assertSame(71, self::assertSucceeded($this->receipts->listForTrigger($id))[0]->jobId);
        self::assertSame([], $this->events);
    }

    /**
     * The wizard ends a trigger's URL with its name for the reader. Only the id finds the
     * trigger, so a name that no longer matches, after a rename, still fires it.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $body
     */
    #[DataProvider('everySource')]
    public function testTheNameSegmentIsIgnored(string $source, string $method, array $query, array $headers, array $body): void
    {
        $token = 'tbr_route_named_' . $source;
        $id = $this->trigger($source, TaskKeys::of(CleanSubtitleFiles::class), $token);
        $fill = static fn(mixed $value): mixed => is_string($value)
            ? str_replace(['%token%', '%basic%'], [$token, base64_encode('token:' . $token)], $value)
            : $value;
        $answer = Result::successWithArray(['job_id' => 72, 'status' => 'queued']);
        $this->lifecycle->method($source === 'bazarr' ? 'launchDelayed' : 'launch')->willReturn($answer);

        $response = $this->dispatch($method, $this->hook($id) . '/an-old-name', array_map($fill, $query), array_map($fill, $headers), $body);

        self::assertSame($source === 'bazarr' ? 200 : 202, $response->getStatusCode());
        self::assertSame(['queued'], $this->outcomes($id));
    }

    /**
     * Bazarr 1.6.2 tests a URL containing `/triggers/` by requesting `<base>/stats` with the
     * same Basic credentials. The trigger of that token keeps a test receipt, and a token
     * that fires no trigger fails the test.
     */
    public function testBazarrsTestReachesTheTriggerOfItsToken(): void
    {
        $id = $this->trigger('bazarr', TaskKeys::of(CleanSubtitleFiles::class), 'tbr_route_stats');
        $other = $this->trigger('bazarr', TaskKeys::of(CleanSubtitleFiles::class), 'tbr_route_other');
        $this->mintToken('tbr_route_unbound');
        $basic = static fn(string $token): array => ['Authorization' => 'Basic ' . base64_encode('token:' . $token)];
        $this->lifecycle->expects(self::never())->method('launch');

        self::assertSame(200, $this->dispatch('GET', '/hooks/stats', [], $basic('tbr_route_stats'))->getStatusCode());
        self::assertSame(404, $this->dispatch('GET', '/hooks/stats', [], $basic('tbr_route_unbound'))->getStatusCode());

        self::assertSame(['test'], $this->outcomes($id));
        self::assertSame([], $this->outcomes($other));
    }

    /**
     * A Bazarr of each supported release, its call built from its own source by the stand-in and
     * read through the route as PHP reads a query. 1.5.6 and 1.6.0 name the folder, so the task
     * waits for the folder to settle. 1.6.2 names the subtitle, so the task runs on it at once.
     *
     * @return iterable<string, array{string}>
     */
    public static function bazarrReleases(): iterable
    {
        yield 'Bazarr 1.5.6' => [BazarrWebhookStandIn::V1_5_6];
        yield 'Bazarr 1.6.0' => [BazarrWebhookStandIn::V1_6_0];
        yield 'Bazarr 1.6.2' => [BazarrWebhookStandIn::V1_6_2];
    }

    #[DataProvider('bazarrReleases')]
    public function testEachBazarrReleaseFiresItsTriggerOnTheRightFile(string $version): void
    {
        $id = $this->trigger('bazarr', TaskKeys::of(CleanSubtitleFiles::class), 'tbr_release');
        $folder = $this->createTemporaryDirectory('bazarr-release') . '/Show Name (2024)/Season 01';
        mkdir($folder, 0o777, true);
        $video = $folder . '/Show Name - S01E02 - Café & Co.mkv';
        $subtitle = $folder . '/Show Name - S01E02 - Café & Co.en.srt';
        file_put_contents($video, 'video');
        file_put_contents($subtitle, "1\n00:00:01,000 --> 00:00:02,000\nHello.\n\n");
        $launched = [];
        $answer = Result::successWithArray(['job_id' => 73, 'status' => 'queued']);
        $capture = static function (array $input) use (&$launched, $answer): Result {
            $launched[] = $input['target_paths'];

            return $answer;
        };
        $atOnce = !in_array($version, BazarrWebhookStandIn::FOLDER_ONLY, true);
        $this->lifecycle->expects($atOnce ? self::once() : self::never())->method('launch')->willReturnCallback($capture);
        $this->lifecycle->expects($atOnce ? self::never() : self::once())->method('launchDelayed')->willReturnCallback($capture);

        $standIn = new BazarrWebhookStandIn('http://tabularr.local:7676' . $this->hook($id) . '/bazarr', 'token', 'tbr_release');
        $response = $this->router->dispatch($standIn->download($version, $subtitle, $video, 'English'));

        self::assertNotNull($response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([[$atOnce ? $subtitle : $folder]], $launched);
        self::assertSame(['queued'], $this->outcomes($id));
    }

    /** A deletion from 1.6.2 starts nothing, and one from an older release reads as the folder it names. */
    #[DataProvider('bazarrReleases')]
    public function testEachBazarrReleasesDeletion(string $version): void
    {
        $id = $this->trigger('bazarr', TaskKeys::of(CleanSubtitleFiles::class), 'tbr_release_delete');
        $folderOnly = in_array($version, BazarrWebhookStandIn::FOLDER_ONLY, true);
        $this->lifecycle->expects(self::never())->method('launch');
        $this->lifecycle->expects($folderOnly ? self::once() : self::never())->method('launchDelayed')
            ->willReturn(Result::successWithArray(['job_id' => 74, 'status' => 'queued']));

        $standIn = new BazarrWebhookStandIn('http://tabularr.local:7676' . $this->hook($id), 'token', 'tbr_release_delete');
        $response = $this->router->dispatch($standIn->deletion($version, '/media/Show/S01E01.en.srt', '/media/Show/S01E01.mkv', 'en'));

        self::assertNotNull($response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([$folderOnly ? 'queued' : 'ignored'], $this->outcomes($id));
    }

    /** A Bazarr 1.6.2 deletion reaches the trigger and launches nothing. */
    public function testABazarrDeletionThroughTheRouteIsIgnored(): void
    {
        $id = $this->trigger('bazarr', TaskKeys::of(CleanSubtitleFiles::class), 'tbr_route_delete');
        $this->lifecycle->expects(self::never())->method('launch');
        $this->lifecycle->expects(self::never())->method('launchDelayed');

        $response = $this->dispatch('GET', $this->hook($id), [
            'path' => '/media/Show',
            'action_type' => 'delete',
            'subtitle_path' => '/media/Show/S01E01.en.srt',
            'media_path' => '/media/Show/S01E01.mkv',
        ], ['Authorization' => 'Basic ' . base64_encode('token:tbr_route_delete')]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ignored'], $this->outcomes($id));
    }

    /** A valid token bound to another trigger gets 403, so a leaked URL fires only its own trigger. */
    public function testAnotherTriggersTokenIsForbidden(): void
    {
        $mine = $this->trigger('sonarr', TaskKeys::of(AddReleaseGroupTags::class), 'tbr_route_mine');
        $this->trigger('radarr', TaskKeys::of(AddReleaseGroupTags::class), 'tbr_route_theirs');
        $this->lifecycle->expects(self::never())->method('launch');

        $response = $this->dispatch('POST', $this->hook($mine), [], ['Authorization' => 'Bearer tbr_route_theirs'], ['eventType' => 'Test']);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['rejected'], $this->outcomes($mine));
        self::assertCount(1, $this->events);
        self::assertSame(EventType::WebhookRejected, $this->events[0]['type']);
        self::assertStringStartsWith('Trigger "Sonarr tbr_route_mine" rejected', $this->events[0]['message']);
    }

    /**
     * The trigger's own token in the query string is refused with 401 and leaves no receipt,
     * because a URL carrying it is stored by its sender and written down by any proxy.
     */
    public function testTheTriggersTokenInTheUrlIsRefused(): void
    {
        $id = $this->trigger('sonarr', TaskKeys::of(AddReleaseGroupTags::class), 'tbr_route_in_url');
        $this->lifecycle->expects(self::never())->method('launch');

        $response = $this->dispatch('POST', $this->hook($id), ['token' => 'tbr_route_in_url'], [], ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/x.mkv']]);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString(ApiAuthGuard::QUERY_TOKEN_ADVICE, $response->getBody());
        self::assertSame(['The API token was sent in the URL, where it is never read.'], $this->refusalReasons($id));
    }

    /**
     * The counted refusals of a trigger, as its count and newest cause, and '' when it has no row.
     *
     * @phpstan-impure
     */
    private function countedRun(int $triggerId): string
    {
        return \App\Core\Utils\Cast::toString($this->db->querySingle("SELECT counted || ':' || ifnull(cause, '') FROM runtime.trigger_refusals WHERE trigger_id = " . $triggerId));
    }

    /** Each refusal before a call is accepted is counted with its cause, and an accepted call ends the run. */
    public function testEachRefusalOfANearCallerIsCountedAndAnAcceptedCallEndsTheRun(): void
    {
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
        $id = $this->trigger('script', TaskKeys::of(CleanSubtitleFiles::class), 'tbr_own');
        $this->mintToken('tbr_other');
        $this->mintToken('tbr_unscoped', ['tasks:run']);
        $path = $this->hook($id);

        $calls = [
            ['POST', [], '1:no_token'],
            ['POST', ['authorization' => 'Bearer tbr_wrong'], '1:bad_token'],
            ['POST', ['authorization' => 'Bearer tbr_unscoped'], '1:missing_scope'],
            ['POST', ['authorization' => 'Bearer tbr_other'], '1:other_token'],
            ['GET', ['authorization' => 'Bearer tbr_own'], '1:wrong_method'],
        ];
        foreach ($calls as [$method, $headers, $run]) {
            self::assertGreaterThanOrEqual(400, $this->dispatch($method, $path, [], $headers)->getStatusCode());
            self::assertSame($run, $this->countedRun($id));
        }

        // The token and the method are right, so the run ends although the body names no file.
        self::assertSame(400, $this->dispatch('POST', $path, [], ['authorization' => 'Bearer tbr_own'])->getStatusCode());
        self::assertSame('0:', $this->countedRun($id));
    }

    /** Refusals from outside the network are not counted until a trigger accepts a call from their address. */
    public function testARemoteAddressCountsOnceACallFromItIsAccepted(): void
    {
        $id = $this->trigger('script', TaskKeys::of(CleanSubtitleFiles::class), 'tbr_own');
        $path = $this->hook($id);
        $this->dispatch('POST', $path);
        $this->dispatch('POST', $path, [], ['authorization' => 'Bearer tbr_wrong']);
        self::assertSame('0:', $this->countedRun($id));

        $this->dispatch('POST', $path, [], ['authorization' => 'Bearer tbr_own']);
        $this->dispatch('POST', $path);
        self::assertSame('1:no_token', $this->countedRun($id));

        $_SERVER['REMOTE_ADDR'] = '203.0.113.99';
        $this->dispatch('POST', $path, [], ['authorization' => 'Bearer tbr_wrong']);
        self::assertSame('1:no_token', $this->countedRun($id));
    }

    /** Wrong calls leave one row, whichever addresses and trigger ids they name. */
    public function testWrongCallsNeverGrowTheRuntimeTables(): void
    {
        $id = $this->trigger('script', TaskKeys::of(CleanSubtitleFiles::class), 'tbr_own');
        for ($call = 0; $call < 1_000; $call++) {
            $_SERVER['REMOTE_ADDR'] = '203.0.' . intdiv($call, 250) . '.' . ($call % 250);
            $this->dispatch('POST', $call % 2 === 0 ? $this->hook($id) : '/hooks/triggers/' . str_repeat('e', 31) . ($call % 10));
        }

        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM runtime.trigger_refusals'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM runtime.trigger_receipts'));
        self::assertSame('0:', $this->countedRun($id));
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, array<string, mixed>}> */
    public static function pathsThatEndInASpace(): iterable
    {
        yield 'a script' => ['script', 'POST', [], ['targetPaths' => ['/media/Movies/Show ']]];
        yield 'a Bazarr that names the folder' => ['bazarr', 'GET', ['path' => '/media/Movies/Show '], []];
        yield 'Sonarr' => ['sonarr', 'POST', [], ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/Movies/Show ']]];
    }

    /**
     * A folder's name may end in a space, and the name without it can be another folder's.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     */
    #[DataProvider('pathsThatEndInASpace')]
    public function testAPathReachesTheLaunchWhole(string $source, string $method, array $query, array $body): void
    {
        $id = $this->trigger($source, TaskKeys::of(CleanSubtitleFiles::class), 'tbr_own');
        $launched = [];
        $this->lifecycle->method($source === 'bazarr' ? 'launchDelayed' : 'launch')->willReturnCallback(static function (array $input) use (&$launched): Result {
            $launched[] = $input['target_paths'];

            return Result::successWithArray(['job_id' => 71, 'status' => 'queued']);
        });

        $this->dispatch($method, $this->hook($id), $query, ['authorization' => 'Bearer tbr_own'], $body);

        self::assertSame([['/media/Movies/Show ']], $launched);
    }

    /**
     * Get Recent Changes from Metadata Providers works on every title a metadata provider
     * changed, and its provider pass asks for no title at the paths of its run, so a trigger of
     * it is refused with the sentence that names that target, and Sonarr's call starts nothing.
     */
    public function testATriggerOfGetRecentChangesFromMetadataProvidersStartsNothing(): void
    {
        // A trigger saved on, as one made before Add Trigger left the task out was.
        $id = $this->trigger('sonarr', TaskKeys::scan('refresh-metadata-providers'), 'tbr_recent', enabled: false);
        $this->db->exec('UPDATE triggers SET is_enabled = 1 WHERE id = ' . $id);
        $launched = [];
        $this->lifecycle->method('launch')->willReturnCallback(static function (array $input) use (&$launched): Result {
            $launched[] = [$input['task_key'], $input['target_paths']];

            return Result::successWithArray(['job_id' => 72, 'status' => 'queued']);
        });

        $response = $this->dispatch('POST', $this->hook($id), [], ['authorization' => 'Bearer tbr_recent'], ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/Shows/Copper Valley/Season 02/Copper Valley - S02E01.mkv']]);

        self::assertSame([], $launched);
        self::assertStringContainsString('A trigger cannot start Get Recent Changes from Metadata Providers, because it works on every title a metadata provider changed and not on the files that just changed', $response->getBody());
    }

    /** Bazarr's Test says nothing about the calls of another app that holds the same token. */
    public function testBazarrsTestEndsNoRunOfAnotherApp(): void
    {
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
        $bazarr = $this->trigger('bazarr', TaskKeys::of(CleanSubtitleFiles::class), 'tbr_own');
        $sonarr = self::assertSucceeded($this->triggers->create('Sonarr', 'sonarr', TaskKeys::of(CleanSubtitleFiles::class), [], self::assertSucceeded($this->triggers->getById($bazarr))->tokenId, true));
        $this->dispatch('GET', $this->hook($bazarr));
        $this->dispatch('POST', $this->hook($sonarr));

        self::assertSame(200, $this->dispatch('GET', '/hooks/stats', [], ['authorization' => 'Bearer tbr_own'])->getStatusCode());

        self::assertSame(['0:', '1:no_token'], [$this->countedRun($bazarr), $this->countedRun($sonarr)]);
    }

    /** Bazarr's Test button reaches the trigger, so it ends a run too. */
    public function testBazarrsTestEndsTheRun(): void
    {
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
        $id = $this->trigger('bazarr', TaskKeys::of(CleanSubtitleFiles::class), 'tbr_own');
        $this->dispatch('GET', $this->hook($id));
        self::assertSame('1:no_token', $this->countedRun($id));

        self::assertSame(200, $this->dispatch('GET', '/hooks/stats', [], ['authorization' => 'Bearer tbr_own'])->getStatusCode());

        self::assertSame('0:', $this->countedRun($id));
    }

    /** A token that may launch tasks but not fire triggers is refused here, which is what the scope limits. */
    public function testATokenWithoutTheFireScopeIsForbidden(): void
    {
        $id = $this->trigger('sonarr', TaskKeys::of(AddReleaseGroupTags::class), 'tbr_route_bound');
        $this->mintToken('tbr_route_launch', ['tasks:run']);
        $this->lifecycle->expects(self::never())->method('launch');

        $response = $this->dispatch('POST', $this->hook($id), [], ['Authorization' => 'Bearer tbr_route_launch'], ['eventType' => 'Test']);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['rejected'], $this->outcomes($id));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function refusedCredentials(): iterable
    {
        yield 'an unknown token' => ['tbr_route_wrong', null];
        yield 'a revoked token' => ['tbr_route_revoked', 'revoke'];
        yield 'an expired token' => ['tbr_route_expired', 'expire'];
    }

    /** A credential that does not authenticate is a flat 401, and the trigger keeps it as its refusal. */
    #[DataProvider('refusedCredentials')]
    public function testACredentialThatDoesNotAuthenticateIsRefused(string $token, ?string $state): void
    {
        $id = $this->trigger('sonarr', TaskKeys::of(AddReleaseGroupTags::class), 'tbr_route_real');
        if ($state === 'revoke') {
            self::assertSucceeded($this->tokens->revoke($this->mintToken($token)));
        }
        if ($state === 'expire') {
            $this->mintToken($token, expiresAt: '2020-01-01 00:00:00');
        }

        $response = $this->dispatch('POST', $this->hook($id), [], ['Authorization' => 'Bearer ' . $token], ['eventType' => 'Test']);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(['The API token is invalid, revoked, or expired.'], $this->refusalReasons($id));
    }

    /**
     * An app still calling a trigger of an earlier installation sends a token this one never
     * issued, at a trigger this one does not have. Its Events row says to remove the webhook,
     * after the address a blocklist reads.
     */
    public function testACallToATriggerOfAnEarlierInstallationSaysToRemoveItsWebhook(): void
    {
        $this->trigger('sonarr', TaskKeys::of(AddReleaseGroupTags::class), 'tbr_route_real');

        $response = $this->dispatch('POST', '/hooks/triggers/5/sonarr-clean-subtitle-files', [], ['Authorization' => 'Bearer tbr_earlier_install'], ['eventType' => 'Download']);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame([
            'API token refused from ' . self::CLIENT_IP . ': 401 unauthorized for POST /hooks/triggers/5/{name}: the API token is invalid, revoked, or expired. '
            . TriggerHookController::EARLIER_INSTALLATION_ADVICE,
        ], $this->warnings);
        self::assertSame("Another app still calls a trigger of an earlier installation. Remove that webhook in the calling app's Connect settings.", TriggerHookController::EARLIER_INSTALLATION_ADVICE);
    }

    /** A trigger of this installation, at its URL or at the old one a settings file held, is not another installation's. */
    public function testARefusalAtATriggerOfThisInstallationGivesNoSuchAdvice(): void
    {
        $id = $this->trigger('sonarr', TaskKeys::of(AddReleaseGroupTags::class), 'tbr_route_real');
        self::assertSucceeded($this->triggers->retireHookPath($id, '/hooks/triggers/5'));

        $this->dispatch('POST', $this->hook($id), [], ['Authorization' => 'Bearer tbr_route_wrong'], ['eventType' => 'Download']);
        $this->dispatch('POST', '/hooks/triggers/5', [], ['Authorization' => 'Bearer tbr_route_wrong'], ['eventType' => 'Download']);
        $this->dispatch('POST', '/hooks/triggers/6', [], [], ['eventType' => 'Download']);

        self::assertCount(3, $this->warnings);
        foreach ($this->warnings as $warning) {
            self::assertStringNotContainsString('earlier installation', $warning);
        }
    }

    /** A disabled trigger answers 200 with ignored, so its app does not retry, and keeps an ignored receipt. */
    public function testADisabledTriggerIsIgnoredWith200(): void
    {
        $id = $this->trigger('sonarr', TaskKeys::of(AddReleaseGroupTags::class), 'tbr_route_off', enabled: false);
        $this->lifecycle->expects(self::never())->method('launch');

        $response = $this->dispatch('POST', $this->hook($id), [], ['Authorization' => 'Bearer tbr_route_off'], ['eventType' => 'Download', 'episodeFile' => ['path' => '/media/x.mkv']]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"ignored":true', $response->getBody());
        self::assertSame(['ignored'], $this->outcomes($id));
    }

    /** A containerized caller's own path dialect is translated through its token before the launch. */
    public function testTheCallersOwnPathDialectIsTranslatedThroughItsToken(): void
    {
        $token = self::assertSucceeded($this->tokens->create('Bazarr in a container', 'tbr_route_mapped', [ApiTokenService::SCOPE_TRIGGERS_FIRE], [['remote' => '/data/media', 'local' => '/media']]));
        $id = self::assertSucceeded($this->triggers->create('Bazarr', 'bazarr', TaskKeys::of(CleanSubtitleFiles::class), [], $token, true));
        $this->lifecycle->expects(self::once())->method('launchDelayed')
            ->with(self::callback(static fn(array $input): bool => $input['target_paths'] === ['/media/Movies/Mother (2025)']), SettingsRegistry::WEBHOOK_DIRECTORY_SETTLE_SECONDS)
            ->willReturn(Result::successWithArray(['job_id' => 55]));

        $response = $this->dispatch('GET', $this->hook($id), ['path' => '/data/media/Movies/Mother (2025)'], ['Authorization' => 'Basic ' . base64_encode('token:tbr_route_mapped')]);

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * Basic credentials stay the hooks' own form. On the public API they are no token, so the
     * kernel gates the request as a browser's, which needs the session.
     */
    public function testBasicCredentialsAreATokenOnlyOnAHook(): void
    {
        $basic = ['Authorization' => 'Basic ' . base64_encode('token:tbr_route_basic_only')];
        $registry = new PublicRouteRegistry();

        self::assertFalse($registry->carriesItsOwnCredential(new Request('POST', '/api/v1/jobs', [], $basic)));
        self::assertTrue($registry->carriesItsOwnCredential(new Request('GET', '/hooks/triggers/12', [], $basic)));
    }

    /**
     * A connection module that adds a webhook reader gets triggers for its type, through the
     * unchanged production route.
     */
    public function testAModulesWebhookReaderFiresItsTrigger(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('melody', ConnectionRole::MediaManager, 'Melody Music', 1234, null, ScanRequests::Off, MediaKind::Music),
        ];
        FakeConnectionModule::$services = [FakeMediaManagerWebhookReader::class];
        ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeConnectionModule::class]);
        try {
            $this->db->close();
            $this->build(WebhookReadersFactory::create());
            self::assertContains('melody', $this->triggers->sources());
            $id = $this->trigger('melody', TaskKeys::of(AddReleaseGroupTags::class), 'tbr_route_melody');
            $this->lifecycle->expects(self::once())->method('launch')
                ->with(self::callback(static fn(array $input): bool => $input['target_paths'] === ['/music/Example/01.flac']
                    && $input['trigger_source'] === 'melody' && $input['writer_handover'] === true))
                ->willReturn(Result::successWithArray(['job_id' => 42]));

            $response = $this->dispatch('POST', $this->hook($id), [], ['Authorization' => 'Bearer tbr_route_melody'], ['eventType' => 'MusicReady', 'finishedFile' => '/music/Example/01.flac']);

            self::assertSame(202, $response->getStatusCode());
            self::assertSame(['queued'], $this->outcomes($id));
        } finally {
            FakeConnectionModule::$descriptors = [];
            FakeConnectionModule::$services = [];
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }
}
