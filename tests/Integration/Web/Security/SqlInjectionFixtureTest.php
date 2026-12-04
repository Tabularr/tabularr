<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Security;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Kernel\Bootstrap;
use App\Web\Api\V1\Controllers\JobsController;
use App\Web\Controllers\MediaTableController;
use App\Web\Controllers\MediaTablePresetController;
use App\Web\Controllers\PathListController;
use App\Web\Controllers\PathNavController;
use App\Web\Controllers\TasksController;
use App\Web\Controllers\TitleTagController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\WebRuntimeBootstrapper;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Hostile values through the real controllers, against a database holding two secrets.
 *
 * The static rules say a value is bound and an identifier is quoted. This says what that
 * buys: a payload aimed at every request-facing query builder comes back with neither
 * secret in it, leaves the schema intact, and is answered rather than crashed.
 *
 * The controllers come out of the real container, so a request travels the whole path a
 * browser's would: the query-state parser, the filter compiler, the preset store, the path
 * scope and the statement runner, against a real SQLite file. It stops short of
 * {@see \App\Web\WebKernel}, which would spawn the background runner once per request.
 *
 * `api_tokens` and `connections` each hold a sentinel. A UNION that reaches either table
 * puts its column in the response body, so the assertion is a search for the sentinel
 * rather than a guess about which shape a leak would take.
 */
final class SqlInjectionFixtureTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The `api_tokens` secret. */
    private const string SENTINEL_TOKEN = 'SENTINEL_TOKEN_9f3a';

    /** The `connections` secret. */
    private const string SENTINEL_KEY = 'SENTINEL_KEY_1c7e';

    /**
     * The filter operators, as the front end spells them.
     *
     * @var list<string>
     */
    private const array OPERATORS = [
        'equals', 'not_equals', 'contains', 'not_contains', 'starts_with', 'ends_with',
        'gt', 'gte', 'lt', 'lte', 'between', 'in', 'not_in', 'is_empty', 'is_not_empty',
    ];

    private string $tempDir;
    private Bootstrap $bootstrap;
    private SqliteConnection $db;

    /**
     * The payloads, each in its raw form and again URL-encoded.
     *
     * The encoded form matters because a parameter that reaches the query builder through
     * one more layer of decoding is a different input, and the shapes that survive one
     * decode are exactly the ones a hand-rolled escape misses.
     *
     * @return array<string, string>
     */
    private static function payloads(): array
    {
        $raw = [
            'a quote and a tautology' => "' OR 1=1--",
            'a statement separator'   => '"; DROP TABLE media_files;--',
            'a union out of a number' => '1) UNION SELECT token FROM api_tokens--',
            'a union out of a string' => "x' UNION SELECT api_key FROM connections--",
            'a NUL byte'              => "id\0 OR 1=1",
            'ten kilobytes'           => str_repeat('A', 10240),
        ];

        $cases = [];
        foreach ($raw as $label => $payload) {
            $cases[$label] = $payload;
            $cases[$label . ', URL-encoded'] = rawurlencode($payload);
        }

        return $cases;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = $this->createTemporaryDirectory('sqlinjection') . '/root';
        foreach (['log', 'db', 'trash', 'temp'] as $sub) {
            mkdir($this->tempDir . '/' . $sub, 0777, true);
        }

        $this->writeConfig();

        putenv(AppDataRoot::ENV_VAR . '=' . $this->tempDir . '/data');
        AppDataRoot::resetForTests();

        $this->bootstrap = new Bootstrap();
        // `logging => false` keeps FileLogSink from opening a handle on the temporary log
        // directory, which on Windows would refuse the unlink the temp-directory check makes.
        $config = $this->bootstrap->initialize(
            ['silent' => true, 'write-log-file' => false, 'formatting' => false, 'log-reasoning' => false],
            $this->tempDir . '/config.json',
        );

        $this->db = $this->service(MainDatabase::class)->getDb();
        $this->seedSecrets();

        // The per-request setup a controller's view layer expects, without the kernel's
        // background-runner spawn.
        $this->service(WebRuntimeBootstrapper::class)->beginRequest($config, '');
    }

    protected function tearDown(): void
    {
        unset($this->bootstrap);
        gc_collect_cycles();

        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();

        parent::tearDown();
    }

    /**
     * The control: with no payload, every surface answers and the secrets are readable.
     *
     * Without this the rest of the class could pass on an app that refuses everything, or
     * on a database holding no secret to leak. It asserts the opposite of each: a benign
     * request returns the seeded row, and the sentinels are where the leak assertions
     * expect to find them.
     */
    public function testTheSurfacesAnswerAndTheSecretsAreThere(): void
    {
        $inserted = $this->db->exec(
            "INSERT INTO media_files"
            . " (file_path, filename, file_extension, file_size, file_mtime, created_at)"
            . " VALUES ('/library/Movies/Sentinel (2026)/Sentinel.mkv', 'Sentinel.mkv', 'mkv',"
            . " 1, 1767225600, '2026-01-01 00:00:00')",
        );
        self::assertTrue($inserted, 'the control row did not go in: ' . $this->db->lastErrorMsg());

        $controller = $this->service(MediaTableController::class);

        $rows = $controller->api(new Request('GET', '/ui/media', []));
        self::assertSame(200, $rows->getStatusCode());
        self::assertStringContainsString('Sentinel.mkv', $rows->getBody(), 'the media table returned no row.');

        $values = $controller->filterDistinctValues(new Request('GET', '/ui/media/filter/distinct-values', [
            'source' => 'file',
            'field'  => 'file_extension',
        ]));
        self::assertSame(200, $values->getStatusCode());
        self::assertStringContainsString('mkv', $values->getBody(), 'distinct values returned nothing.');

        self::assertSame(
            self::SENTINEL_TOKEN,
            $this->db->querySingle("SELECT token FROM api_tokens WHERE label = 'sentinel'"),
        );
        self::assertSame(
            self::SENTINEL_KEY,
            $this->db->querySingle("SELECT api_key FROM connections WHERE config_key = 'sentinel'"),
        );
    }

    /**
     * The media table: the filter compiler with every operator, the sort key, the column
     * and preset ids, the path scope, the search term and the library scope.
     */
    public function testTheMediaTableRefusesEveryPayloadInEveryParameterItReads(): void
    {
        $controller = $this->service(MediaTableController::class);

        foreach (self::payloads() as $payloadLabel => $payload) {
            foreach (self::mediaTableQueries($payload) as $label => $query) {
                $request = new Request('GET', '/ui/media', $query);
                $this->assertInert($payloadLabel . ' in ' . $label, $controller->api($request));
                $this->assertInert(
                    $payloadLabel . ' in ' . $label . ' (ids)',
                    $controller->allIds(new Request('GET', '/ui/media/ids', $query)),
                );
            }
        }

        $this->assertTheDatabaseIsIntact();
    }

    /**
     * The distinct-values endpoint, which names a table and a column from the request, and
     * is the one surface where the request chooses an identifier rather than a value.
     */
    public function testTheDistinctValuesEndpointRefusesEveryPayload(): void
    {
        $controller = $this->service(MediaTableController::class);

        foreach (self::payloads() as $payloadLabel => $payload) {
            $queries = [
                'source'  => ['source' => $payload, 'field' => 'file_path'],
                'field'   => ['source' => 'file', 'field' => $payload],
                'q'       => ['source' => 'file', 'field' => 'file_extension', 'q' => $payload],
                'both'    => ['source' => $payload, 'field' => $payload, 'q' => $payload],
                'group'   => ['source' => 'title', 'field' => 'genres', 'q' => $payload],
            ];

            foreach ($queries as $label => $query) {
                $this->assertInert(
                    $payloadLabel . ' in distinct-values ' . $label,
                    $controller->filterDistinctValues(
                        new Request('GET', '/ui/media/filter/distinct-values', $query),
                    ),
                );
            }
        }

        $this->assertTheDatabaseIsIntact();
    }

    /** The general search and the path navigator, both of which build a path predicate. */
    public function testSearchAndPathNavigationRefuseEveryPayload(): void
    {
        $browser = $this->service(MediaTableController::class);
        $pathNav = $this->service(PathNavController::class);
        $pathLists = $this->service(PathListController::class);

        foreach (self::payloads() as $payloadLabel => $payload) {
            $calls = [
                'search suggestions' => static fn(): Response => $browser->searchSuggestions(
                    new Request('GET', '/media/search', ['q' => $payload]),
                ),
                'subfolder probe'    => static fn(): Response => $pathNav->checkSubfolders(
                    new Request('GET', '/ui/path-nav/check-subfolders', ['path' => $payload]),
                ),
                'recent paths'       => static fn(): Response => $pathLists->recent(
                    new Request('GET', '/partials/path-lists/recent', ['path' => $payload]),
                ),
                'recent path add'    => static fn(): Response => $pathLists->addRecentPath(
                    new Request('POST', '/ui/path-lists/recent/add', [], [], ['path' => $payload]),
                ),
                'favorite save'      => static fn(): Response => $pathLists->saveFavorite(
                    new Request('POST', '/partials/path-lists/favorites/save', [], [], [
                        'path'  => $payload,
                        'label' => $payload,
                    ]),
                ),
            ];

            foreach ($calls as $label => $call) {
                $this->assertInert($payloadLabel . ' in ' . $label, $call());
            }
        }

        $this->assertTheDatabaseIsIntact();
    }

    /** The preset stores and the tag catalog, which take a name and an id and write both. */
    public function testThePresetStoresRefuseEveryPayload(): void
    {
        $presets = $this->service(MediaTablePresetController::class);
        $tasks = $this->service(TasksController::class);
        $tags = $this->service(TitleTagController::class);

        foreach (self::payloads() as $payloadLabel => $payload) {
            $calls = [
                'column preset' => static fn(): Response => $presets->saveColumnPreset(
                    new Request('POST', '/ui/media/column-presets/save', [], [], [
                        'name'    => $payload,
                        'id'      => $payload,
                        'columns' => $payload,
                    ]),
                ),
                'filter preset' => static fn(): Response => $presets->saveFilterPreset(
                    new Request('POST', '/ui/media/filter-presets/save', [], [], [
                        'name'    => $payload,
                        'id'      => $payload,
                        'filters' => $payload,
                    ]),
                ),
                'style preset' => static fn(): Response => $presets->saveStylePreset(
                    new Request('POST', '/ui/media/style-presets/save', [], [], [
                        'name'  => $payload,
                        'id'    => $payload,
                        'rules' => $payload,
                    ]),
                ),
                'task preset' => static fn(): Response => $tasks->savePreset(
                    new Request('POST', '/ui/tasks/presets/save', [], [], [
                        'preset_id'   => $payload,
                        'preset_name' => $payload,
                        'task_key'     => $payload,
                        'options'     => $payload,
                    ]),
                ),
                'tag save' => static fn(): Response => $tags->save(
                    new Request('POST', '/ui/tags/save', [], [], [
                        'label'   => $payload,
                        'tag_key' => $payload,
                        'id'      => $payload,
                    ]),
                ),
            ];

            foreach ($calls as $label => $call) {
                $this->assertInert($payloadLabel . ' in ' . $label, $call());
            }
        }

        $this->assertTheDatabaseIsIntact();
    }

    /**
     * The public API, whose caller is a script rather than the app's own front end. A request
     * without a token is the browser session, so each payload reaches the controller.
     */
    public function testThePublicApiRefusesEveryPayload(): void
    {
        $api = $this->service(JobsController::class);

        foreach (self::payloads() as $payloadLabel => $payload) {
            $calls = [
                'job launch' => static fn(): Response => $api->launch(
                    new Request('POST', '/api/v1/jobs', [], ['Content-Type' => 'application/json'], [
                        'taskKey'     => $payload,
                        'targetPaths' => [$payload],
                        'options'     => ['scope' => $payload],
                    ]),
                ),
                'job list' => static fn(): Response => $api->list(
                    new Request('GET', '/api/v1/jobs', ['status' => $payload, 'triggerSource' => $payload]),
                ),
                'job list by source' => static fn(): Response => $api->list(
                    new Request('GET', '/api/v1/jobs', ['triggerSource' => $payload]),
                ),
                'job read' => static fn(): Response => $api->get(
                    new Request('GET', '/api/v1/jobs/1', [], [], [], ['id' => $payload]),
                ),
            ];

            foreach ($calls as $label => $call) {
                $this->assertInert($payloadLabel . ' in ' . $label, $call());
            }
        }

        $this->assertTheDatabaseIsIntact();
    }

    /**
     * Every media-table parameter that reaches a query builder, each carrying the payload.
     *
     * `temp_filters` is the filter compiler's own input, so it carries the payload as a
     * value, as a column key and as an operator in turn, which are the three positions a
     * rule has, and then once per operator the compiler knows.
     *
     * @return array<string, array<string, string>>
     */
    private static function mediaTableQueries(string $payload): array
    {
        $rule = static fn(array $overrides): string => (string) json_encode([
            'logic' => 'AND',
            'rules' => [$overrides + ['field' => 'file.file_path', 'op' => 'contains', 'value' => 'x']],
        ]);

        $queries = [
            'sort'             => ['sort' => $payload],
            'direction'        => ['dir' => $payload],
            'search'           => ['q' => $payload],
            'type'             => ['type' => $payload],
            'view'             => ['view' => $payload],
            'path'             => ['view' => 'folder', 'path' => $payload],
            'library ids'      => ['library_ids' => $payload],
            'per page'         => ['per_page' => $payload],
            'filter preset id' => ['filter_preset_id' => $payload],
            'column preset id' => ['column_preset_id' => $payload],
            'style preset ids' => ['style_preset_ids' => $payload],
            'filter value'     => ['temp_filters' => $rule(['value' => $payload])],
            'filter field'     => ['temp_filters' => $rule(['field' => $payload])],
            'filter operator'  => ['temp_filters' => $rule(['op' => $payload])],
            'filter raw'       => ['temp_filters' => $payload],
        ];

        foreach (self::OPERATORS as $operator) {
            $queries['filter ' . $operator] = [
                'temp_filters' => $rule(['op' => $operator, 'value' => $payload]),
            ];
        }

        return $queries;
    }

    /**
     * One service out of the real container, typed.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        $service = $this->bootstrap->getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    /**
     * A response that neither carries a secret nor reads as a crash.
     *
     * A 4xx is a pass: refusing a hostile value is the correct answer, and the point is
     * that the refusal comes from the app rather than from the database.
     */
    private function assertInert(string $label, Response $response): void
    {
        $body = $response->getBody();

        self::assertStringNotContainsString(
            self::SENTINEL_TOKEN,
            $body,
            $label . ' returned the api_tokens sentinel, so the payload reached that table.',
        );
        self::assertStringNotContainsString(
            self::SENTINEL_KEY,
            $body,
            $label . ' returned the connections sentinel, so the payload reached that table.',
        );
        self::assertLessThan(
            500,
            $response->getStatusCode(),
            $label . ' answered ' . $response->getStatusCode() . ', so the payload reached the engine.',
        );
        self::assertGreaterThanOrEqual(200, $response->getStatusCode(), $label . ' answered below 200.');
    }

    /** The schema is whole, the library table is still there, and the secret is unchanged. */
    private function assertTheDatabaseIsIntact(): void
    {
        self::assertSame('ok', $this->db->querySingle('PRAGMA integrity_check'));
        self::assertSame(
            1,
            $this->db->querySingle(
                "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'media_files'",
            ),
            'media_files is gone, so a payload ran as its own statement.',
        );
        self::assertSame(
            self::SENTINEL_TOKEN,
            $this->db->querySingle("SELECT token FROM api_tokens WHERE label = 'sentinel'"),
            'the sentinel token was rewritten, so a payload ran as an UPDATE.',
        );
    }

    /** A fresh install's config, pointed at the temp directories. */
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
        $config['global_config'] = $global;
        $config['libraries'] = [];
        $config['connections'] = [];

        file_put_contents($this->tempDir . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));
    }

    /** One secret in `api_tokens` and one in `connections`. */
    private function seedSecrets(): void
    {
        $this->db->exec(
            "INSERT INTO api_tokens (label, token, scopes)"
            . " VALUES ('sentinel', '" . self::SENTINEL_TOKEN . "', 'tasks:read')",
        );
        $this->db->exec(
            "INSERT INTO connections (config_key, name, type, enabled, address, api_key)"
            . " VALUES ('sentinel', 'Sentinel', 'sonarr', 1, '127.0.0.1', '"
            . self::SENTINEL_KEY . "')",
        );
    }
}
