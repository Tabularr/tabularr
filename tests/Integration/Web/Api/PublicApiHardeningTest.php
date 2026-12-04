<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Api;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Events\EventFlusher;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Kernel\Bootstrap;
use App\Tasks\User\Convert\Remux;
use App\Web\Api\ApiAuthGuard;
use App\Web\Api\V1\Controllers\JobsController;
use App\Web\Api\V1\Controllers\TasksController;
use App\Web\Controllers\TriggerHookController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\WebRuntimeBootstrapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The public API's and the hooks' hardening, through the real controllers and a real log
 * directory.
 *
 * Three claims that only hold end to end. A token in the webhook's query string never
 * reaches a log file, which is a statement about every line the app writes and not about
 * one call site. A launch naming a path outside the library is refused at the API door with
 * the path named, which is the browser's rule reaching the token-authenticated entry point.
 * And an address that presents ten bad tokens is answered 429 on the eleventh.
 *
 * Logging is on, which is what makes the first claim checkable: the assertion reads the
 * files the app actually wrote. It stops short of {@see \App\Web\WebKernel}, which would
 * spawn the background runner once per request.
 */
final class PublicApiHardeningTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * The seeded token every trigger and launch uses. It is shaped like a real one so a
     * redactor keyed on the `tbr_` prefix would be exercised rather than stepped around, and
     * it is distinctive enough that a match in a log file is this token and not a coincidence.
     */
    private const string SEEDED_TOKEN = 'tbr_webhook_query_token_2b91f7c4';

    /** A token that was never minted, presented the same way a real one would be. */
    private const string REJECTED_TOKEN = 'tbr_never_minted_query_token_7d3e02a1';

    private const string CLIENT_IP = '203.0.113.9';

    /** The library root the seeded row names, and the only place a launch may point. */
    private const string LIBRARY_ROOT = '/library/Movies';

    private string $tempDir;
    private Bootstrap $bootstrap;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = $this->createTemporaryDirectory('apihardening') . '/root';
        foreach (['log', 'db', 'trash', 'temp'] as $sub) {
            mkdir($this->tempDir . '/' . $sub, 0777, true);
        }

        $this->writeConfig();

        $_SERVER['REMOTE_ADDR'] = self::CLIENT_IP;

        putenv(AppDataRoot::ENV_VAR . '=' . $this->tempDir . '/data');
        AppDataRoot::resetForTests();

        $this->bootstrap = new Bootstrap();
        $config = $this->bootstrap->initialize(
            ['silent' => true, 'write-log-file' => true, 'formatting' => false, 'log-reasoning' => true],
            $this->tempDir . '/config.json',
        );

        $this->db = $this->service(MainDatabase::class)->getDb();
        $this->seed();

        $this->service(WebRuntimeBootstrapper::class)->beginRequest($config, '');
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);

        // A sink holds its file open, and on Windows an open handle refuses the unlink, so
        // the temporary directory this test logged into could not be removed. Dropping the
        // container is not enough on its own: the handles go when the sinks are told to
        // release them.
        $logger = $this->bootstrap->getContainer()->get(LoggerInterface::class);
        if ($logger instanceof Logger) {
            $logger->closeFileSinks();
        }

        unset($this->bootstrap);
        gc_collect_cycles();

        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();

        parent::tearDown();
    }

    /**
     * The control: the log directory is written to, and the webhook request reaches it.
     *
     * Every "the token is not in the log" assertion below would pass just as well against a
     * log directory nothing ever wrote to. This asserts the opposite first, so the search
     * that follows is a search through real lines.
     */
    public function testTheLogDirectoryIsWrittenToAtAll(): void
    {
        $this->callWebhookWithARejectedToken();

        $logs = $this->logContents();

        self::assertNotSame('', trim($logs), 'nothing was logged, so the token search proves nothing.');
        self::assertStringContainsString(
            '/hooks/triggers/' . self::uid(1),
            $logs,
            'the webhook request itself is absent from the log, so the search is not looking at this request.',
        );
    }

    /**
     * A valid token sent in the query string is refused and never lands in a log file.
     *
     * A query string is the part of a request every logger is most likely to write down, so
     * the hooks never read one. The log is checked for the token whole and for its secret
     * half, because a line that printed a truncated token would still hold most of one.
     */
    public function testAWebhooksQueryTokenIsRefusedAndNeverReachesALogFile(): void
    {
        $response = $this->callWebhookWithAQueryToken();

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString(ApiAuthGuard::QUERY_TOKEN_ADVICE, $response->getBody());
        self::assertSame(0, $this->jobCount(), 'a query token launched a job.');

        $logs = $this->logContents();

        self::assertStringContainsString(ApiAuthGuard::QUERY_TOKEN_ADVICE, $logs, 'the refusal does not say how to send the token.');
        self::assertStringNotContainsString(self::SEEDED_TOKEN, $logs);
        self::assertStringNotContainsString(substr(self::SEEDED_TOKEN, 4), $logs);
        self::assertStringNotContainsString('token=', $logs);
    }

    /**
     * A rejected header token is not written down either, which is the case that tempts.
     *
     * A refusal is exactly where a logger reaches for the value that was refused, and it is
     * the branch a caller can reach without holding a valid token at all.
     */
    public function testARejectedTokenIsNotLoggedAsTheReason(): void
    {
        $response = $this->callWebhookWithARejectedToken();

        self::assertSame(401, $response->getStatusCode());

        $logs = $this->logContents();
        self::assertStringContainsString('API token refused from', $logs, 'the refusal was not logged at all.');
        self::assertStringNotContainsString(self::REJECTED_TOKEN, $logs);
        self::assertStringNotContainsString(substr(self::REJECTED_TOKEN, 4), $logs);
    }

    /**
     * The refusal line names the address and the route, as SECURITY.md "The API token check
     * has its own bucket" says.
     *
     * An operator reading a burst of 401s needs to know where from and at what. Neither is
     * derivable from the status alone, and the app writes no access log of its own.
     */
    public function testARefusalIsLoggedWithTheAddressAndTheRoute(): void
    {
        $this->jobs()->launch(new Request(
            'POST',
            '/api/v1/jobs',
            [],
            ['Authorization' => 'Bearer tbr_not_a_real_token', 'Content-Type' => 'application/json'],
            ['taskKey' => TaskKeys::of(Remux::class)],
        ));

        $logs = $this->logContents();

        self::assertStringContainsString('API token refused from ' . self::CLIENT_IP . ': 401 unauthorized', $logs);
        self::assertStringContainsString('POST /api/v1/jobs', $logs);
        self::assertStringNotContainsString('tbr_not_a_real_token', $logs);
    }

    #[DataProvider('statsRefusals')]
    public function testAStatsRefusalWritesOneEventWithItsReason(bool $presented, string $reason): void
    {
        $flusher = $this->service(EventFlusher::class);
        $flusher->flush();
        $before = (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.events');
        $headers = $presented ? ['Authorization' => 'Basic ' . base64_encode('token:' . self::REJECTED_TOKEN)] : [];

        $response = $this->hooks()->stats(new Request('GET', '/hooks/stats', [], $headers));
        $flusher->flush();

        self::assertSame(401, $response->getStatusCode());
        self::assertSame($before + 1, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.events'));
        $message = $this->db->querySingle('SELECT message FROM runtime.events ORDER BY id DESC LIMIT 1');
        self::assertIsString($message);
        self::assertStringContainsString('API token refused from ' . self::CLIENT_IP . ': 401 unauthorized for GET /hooks/stats: ' . $reason, $message);
        self::assertSame(1, (int) $this->db->querySingle('SELECT repeat_count FROM runtime.events ORDER BY id DESC LIMIT 1'));
        self::assertStringNotContainsString(self::REJECTED_TOKEN, $message);
        self::assertStringNotContainsString(substr(self::REJECTED_TOKEN, 4), $this->logContents());
    }

    /** @return iterable<string, array{bool, string}> */
    public static function statsRefusals(): iterable
    {
        yield 'missing credentials' => [false, "no API token was sent. Save Bazarr's webhook settings before pressing Test."];
        yield 'invalid Basic credentials' => [true, 'the API token is invalid, revoked, or expired.'];
    }

    /**
     * The eleventh bad token from one address is answered 429 with `Retry-After`.
     *
     * This is the work order's acceptance text, driven through the controller rather than
     * the guard, so the status and the header are the ones a caller would actually receive.
     */
    public function testTheEleventhBadTokenIsAnsweredWithATooManyRequests(): void
    {
        $controller = $this->jobs();

        for ($i = 1; $i <= SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD; $i++) {
            self::assertSame(401, $this->launchWithToken($controller, 'tbr_wrong')->getStatusCode(), 'attempt ' . $i);
        }

        $throttled = $this->launchWithToken($controller, 'tbr_wrong');

        self::assertSame(429, $throttled->getStatusCode());
        self::assertSame(
            (string) SettingsRegistry::API_TOKEN_LOCKOUT_SECONDS,
            $throttled->getHeaders()['Retry-After'] ?? null,
        );
        self::assertArrayNotHasKey('WWW-Authenticate', $throttled->getHeaders());
        self::assertStringContainsString('"code":"throttled"', $throttled->getBody());
    }

    /**
     * A valid token is unaffected by another address's failures, which is the second half of
     * the acceptance text. The bucket is keyed on the address, so a caller that has never
     * failed is never throttled by one that has.
     */
    public function testAnotherAddressesFailuresDoNotThrottleAValidToken(): void
    {
        $controller = $this->jobs();

        for ($i = 1; $i <= SettingsRegistry::API_TOKEN_FAILURE_THRESHOLD + 2; $i++) {
            $this->launchWithToken($controller, 'tbr_wrong');
        }
        self::assertSame(429, $this->launchWithToken($controller, 'tbr_wrong')->getStatusCode());

        $_SERVER['REMOTE_ADDR'] = '198.51.100.4';

        // A real token from the second address, on a read endpoint. It answers 200, which
        // means it passed the throttle and then verified. The endpoint is a read rather than
        // a launch because a launch would start a task worker, and this test is about the
        // bucket rather than about the engine.
        $answered = $this->service(TasksController::class)->list(new Request(
            'GET',
            '/api/v1/tasks',
            [],
            ['Authorization' => 'Bearer ' . self::SEEDED_TOKEN],
        ));

        self::assertSame(200, $answered->getStatusCode());
    }

    /**
     * WO7's rule reaches the API entry point: a launch naming a path outside the library is
     * refused, and the refusal names the path.
     *
     * The check itself lives in `TaskHandler`, where all four triggers meet, and
     * {@see \Tests\Unit\Tasks\Execution\TaskLaunchPathScopeTest} holds it. What this adds is
     * that `POST /api/v1/jobs` actually arrives there and surfaces the refusal as a 400
     * rather than swallowing it or queueing the job anyway.
     */
    public function testALaunchNamingAPathOutsideTheLibraryIsRefusedAtTheApiDoor(): void
    {
        $response = $this->jobs()->launch(new Request(
            'POST',
            '/api/v1/jobs',
            [],
            ['Authorization' => 'Bearer ' . self::SEEDED_TOKEN, 'Content-Type' => 'application/json'],
            [
                'taskKey'     => TaskKeys::of(Remux::class),
                'targetPaths' => ['C:/Windows/System32/calc.exe'],
            ],
        ));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('calc.exe', $response->getBody(), 'the refusal does not name the path.');
        self::assertSame(0, $this->jobCount(), 'a job was created for a refused launch.');
    }

    /** The same rule on a trigger, whose path comes out of the posted payload. */
    public function testAWebhookPayloadNamingAnOutsidePathIsRefused(): void
    {
        $response = $this->hooks()->fire(new Request(
            'POST',
            '/hooks/triggers/' . self::uid(1),
            [],
            ['Authorization' => 'Bearer ' . self::SEEDED_TOKEN],
            // `episodeFile.path` is where Sonarr names the imported file, which is what
            // the adapter reads. A payload naming it anywhere else carries no path at all
            // and is answered 200 as an event with nothing to do.
            ['eventType' => 'Download', 'episodeFile' => ['path' => 'C:/Windows/System32/calc.exe']],
            ['uid' => self::uid(1)],
        ));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(0, $this->jobCount(), 'a job was created for a refused webhook launch.');
    }

    public function testBootIgnoresRetiredTaskOptionsInTheConfigDocument(): void
    {
        $config = $this->service(\App\Config\Config::class);
        self::assertFalse($config->runOptions()->isUpdateVersionTag());
        self::assertSame([], $this->service(\App\Tasks\Execution\TaskRunOptions::class)->all());
        self::assertFalse($this->bootstrap->migrationPending());
        self::assertFalse($this->bootstrap->databaseRefused());
    }

    public function testEmptyLockingTagListsAreRefusedAtTheApiDoor(): void
    {
        $response = $this->jobs()->launch(new Request(
            'POST',
            '/api/v1/jobs',
            [],
            ['Authorization' => 'Bearer ' . self::SEEDED_TOKEN, 'Content-Type' => 'application/json'],
            ['taskKey' => TaskKeys::of(\App\Tasks\User\Manage\AddReleaseGroupTags::class), 'runAll' => true],
        ));

        $this->assertEmptyLockingTagsRefusal($response);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lockingTagWebhooks')]
    public function testEmptyLockingTagListsAreRefusedByTaskKeyWebhook(string $arr): void
    {
        $taskKey = TaskKeys::of(\App\Tasks\User\Manage\AddReleaseGroupTags::class);
        $path = self::LIBRARY_ROOT . '/Show/Show.NF-GROUP.mkv';
        $triggerId = $arr === 'sonarr' ? 2 : 3;
        self::assertSame($taskKey, $this->db->querySingle('SELECT task_key FROM triggers WHERE id = ' . $triggerId));
        $response = $this->hooks()->fire(new Request(
            'POST',
            '/hooks/triggers/' . self::uid($triggerId),
            [],
            ['Authorization' => 'Bearer ' . self::SEEDED_TOKEN],
            ['eventType' => 'Download', $arr === 'sonarr' ? 'episodeFile' : 'movieFile' => ['path' => $path]],
            ['uid' => self::uid($triggerId)],
        ));

        $this->assertEmptyLockingTagsRefusal($response);
    }

    /** @return iterable<string, array{string}> */
    public static function lockingTagWebhooks(): iterable
    {
        yield 'Sonarr' => ['sonarr'];
        yield 'Radarr' => ['radarr'];
    }

    private function assertEmptyLockingTagsRefusal(Response $response): void
    {
        self::assertSame(400, $response->getStatusCode());
        $body = json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('task_launch_failed', $body['code']);
        self::assertSame('Add Release Group Tags requires Release Groups to Tag.', $body['detail']);
        self::assertSame(0, $this->jobCount());
    }

    private function jobs(): JobsController
    {
        return $this->service(JobsController::class);
    }

    private function hooks(): TriggerHookController
    {
        return $this->service(TriggerHookController::class);
    }

    private function launchWithToken(JobsController $controller, string $token): Response
    {
        return $controller->launch(new Request(
            'POST',
            '/api/v1/jobs',
            [],
            ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'],
            ['taskKey' => TaskKeys::of(Remux::class), 'targetPaths' => [self::LIBRARY_ROOT . '/Dune (2021)/Dune.mkv']],
        ));
    }

    private function callWebhookWithAQueryToken(): Response
    {
        return $this->hooks()->fire(new Request(
            'POST',
            '/hooks/triggers/' . self::uid(1),
            ['token' => self::SEEDED_TOKEN],
            [],
            ['eventType' => 'Test'],
            ['uid' => self::uid(1)],
        ));
    }

    private function callWebhookWithARejectedToken(): Response
    {
        return $this->hooks()->fire(new Request(
            'POST',
            '/hooks/triggers/' . self::uid(1),
            [],
            ['Authorization' => 'Bearer ' . self::REJECTED_TOKEN],
            ['eventType' => 'Test'],
            ['uid' => self::uid(1)],
        ));
    }

    /** Every log file the app wrote under this test's data root, concatenated. */
    private function logContents(): string
    {
        $contents = '';
        foreach (glob($this->tempDir . '/log/*') ?: [] as $file) {
            if (is_file($file)) {
                $contents .= (string) file_get_contents($file) . "\n";
            }
        }

        return $contents;
    }

    private function jobCount(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM jobs');
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private function service(string $id): object
    {
        $service = $this->bootstrap->getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }

    private function writeConfig(): void
    {
        $templateResult = (new ConfigDocumentLoader())
            ->load(__DIR__ . '/../../../../src/Config/.config.json.template');
        if ($templateResult->isFailure()) {
            self::fail('Failed to read the bundled config template: ' . $templateResult->getMessage());
        }

        $config = $templateResult->getValue();
        /** @var array<string, mixed> $global */
        $global = isset($config['global_config']) && is_array($config['global_config'])
            ? $config['global_config']
            : [];
        $global['log_dir'] = $this->tempDir . '/log';
        $global['db_dir'] = $this->tempDir . '/db';
        $global['trash_dir'] = $this->tempDir . '/trash';
        $global['temp_dir'] = $this->tempDir . '/temp';
        $global['transcode_dir'] = $this->tempDir . '/temp';
        // The template ships read only, so a writing task is refused before the containment
        // check this file is about ever runs. The fixture is a writable install, which is
        // what an operator running these tasks has. The refusal itself is held by
        // {@see \Tests\Unit\Tasks\Execution\TaskHandlerReadOnlyTest}.
        $global['library_read_only'] = false;
        $global['pinned_streaming_platforms'] = 'retired-platform';
        $global['pinned_release_groups'] = '-retired-group';
        $config['defaults'] = ['update_version_tag' => true];
        $config['global_config'] = $global;
        $config['libraries'] = [];
        $config['connections'] = [];

        file_put_contents($this->tempDir . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));
    }

    /**
     * One library root and one working token.
     *
     * The root is seeded into the database rather than onto the disk, because containment
     * reads the configured roots and never stats them. That is deliberate in
     * {@see \App\Library\Access\LibraryPathGuard}: a share that blipped must not make every
     * path outside the library.
     */
    /** The uid of a seeded trigger, which its hook URL names. */
    private static function uid(int $id): string
    {
        return str_repeat((string) $id, 32);
    }

    private function seed(): void
    {
        $this->db->exec("INSERT INTO libraries (name) VALUES ('Movies')");
        $this->db->exec(
            "INSERT INTO library_paths (library_id, path, media_type)"
            . " VALUES (1, '" . self::LIBRARY_ROOT . "', 'movie')",
        );
        $this->db->exec(
            "INSERT INTO api_tokens (label, token, scopes)"
            . " VALUES ('Sonarr', '" . self::SEEDED_TOKEN . "', 'tasks:run,tasks:read,triggers:fire')",
        );
        // Three triggers bound to that token: one per task and app the webhook cases drive.
        foreach ([[1, 'Sonarr remux', 'sonarr', Remux::class], [2, 'Sonarr tags', 'sonarr', \App\Tasks\User\Manage\AddReleaseGroupTags::class], [3, 'Radarr tags', 'radarr', \App\Tasks\User\Manage\AddReleaseGroupTags::class]] as [$id, $name, $source, $task]) {
            $this->db->exec(sprintf(
                "INSERT INTO triggers (id, uid, name, source, task_key, token_id) VALUES (%d, '%s', '%s', '%s', '%s', 1)",
                $id,
                self::uid($id),
                $name,
                $source,
                TaskKeys::of($task),
            ));
        }
    }
}
