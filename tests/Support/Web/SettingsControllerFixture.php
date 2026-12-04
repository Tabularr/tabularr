<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Http\HttpClient;
use App\Core\Http\OutboundDestinationPolicy;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Kernel\Bootstrap;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\WebRuntimeBootstrapper;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\FakeCurlHttpClient;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Builds settings controllers over disposable configuration, databases, and logs.
 * Outbound HTTP uses the scripted cURL seam.
 */
abstract class SettingsControllerFixture extends TestCase
{
    use CreatesTemporaryDirectories;

    protected string $root;
    private Bootstrap $bootstrap;
    protected SqliteConnection $db;
    protected FakeCurlHttpClient $http;
    protected ViewRenderer $realRenderer;
    /** @var array<string, array<mixed>> */
    protected array $rendered = [];
    private string|false $previousDataDir;
    /** @var array<mixed> */
    private array $previousServer;
    private mixed $previousSession;
    private bool $hadSession;
    /** @var array<string, string> */
    private array $previousIni = [];
    private int $previousErrorReporting;
    private string $previousTimezone;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        foreach (['display_errors', 'display_startup_errors', 'html_errors', 'log_errors'] as $name) {
            $this->previousIni[$name] = (string) ini_get($name);
        }
        $this->previousErrorReporting = error_reporting();
        $this->previousTimezone = date_default_timezone_get();
        $this->previousServer = $_SERVER;
        $this->hadSession = isset($_SESSION);
        $this->previousSession = $_SESSION ?? null;
        $_SESSION = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.50';
        $this->root = $this->createTemporaryDirectory('settings-controller');
        $loaded = (new ConfigDocumentLoader())->load(__DIR__ . '/../../../src/Config/.config.json.template');
        if ($loaded->isFailure()) {
            self::fail($loaded->getMessage());
        }
        $document = $loaded->getValue();
        $global = $this->arrayValue($document['global_config']);
        foreach (['log_dir', 'db_dir', 'trash_dir', 'temp_dir', 'transcode_dir'] as $key) {
            $global[$key] = $this->root . '/' . $key;
            mkdir($this->root . '/' . $key);
        }
        $document['global_config'] = $global;
        $document['libraries'] = [];
        $document['connections'] = [];
        file_put_contents($this->root . '/config.json', json_encode($document, JSON_THROW_ON_ERROR));
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        $this->bootstrap = new Bootstrap();
        $config = $this->bootstrap->initialize(
            ['silent' => true, 'write-log-file' => true, 'formatting' => false, 'log-reasoning' => true],
            $this->root . '/config.json',
        );
        $this->db = $this->service(MainDatabase::class)->getDb();
        $this->http = new FakeCurlHttpClient($this->service(LoggerInterface::class), $this->service(TlsVerificationPolicy::class), $this->service(OutboundDestinationPolicy::class));
        $this->replace(HttpClient::class, $this->http);
        $this->realRenderer = $this->service(ViewRenderer::class);
        $this->service(WebRuntimeBootstrapper::class)->beginRequest($config, 'fixture-nonce');
        $renderer = self::createStub(ViewRenderer::class);
        $renderer->method('render')->willReturnCallback(function (string $template, array $data = []): string {
            $this->rendered[$template] = $data;
            return 'rendered:' . $template;
        });
        $this->replace(ViewRenderer::class, $renderer);
    }

    protected function tearDown(): void
    {
        if (isset($this->bootstrap)) {
            $logger = $this->service(LoggerInterface::class);
            if ($logger instanceof Logger) {
                $logger->closeFileSinks();
            }
            $this->service(MainDatabase::class)->close();
            unset($this->bootstrap);
        }
        gc_collect_cycles();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        foreach ($this->previousIni as $name => $value) {
            ini_set($name, $value);
        }
        error_reporting($this->previousErrorReporting);
        date_default_timezone_set($this->previousTimezone);
        $_SERVER = $this->previousServer;
        if ($this->hadSession) {
            $_SESSION = $this->previousSession;
        } else {
            unset($_SESSION);
        }
        parent::tearDown();
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    protected function service(string $id): object
    {
        $service = $this->bootstrap->getContainer()->get($id);
        if (!$service instanceof $id) {
            self::fail('The container returned an unexpected service for ' . $id);
        }
        return $service;
    }

    /** @param class-string $id */
    protected function replace(string $id, object $service): void
    {
        $this->bootstrap->getContainer()->set($id, $service);
    }

    /**
     * Builds these services again from the container, in order, so a service replaced after the
     * boot built them reaches them. The fixture's boot builds the save bracket of connections, so
     * a test that replaces one of its parts rebuilds it and each service that holds it.
     *
     * @param class-string ...$ids
     */
    protected function rebuild(string ...$ids): void
    {
        $container = $this->bootstrap->getContainer();
        foreach ($ids as $id) {
            $container->set($id, $container->make($id));
        }
    }

    /** @param array<string, mixed> $body */
    protected function post(string $path, array $body = []): Request
    {
        return new Request('POST', $path, [], [], $body);
    }

    /** @return array{int, mixed} */
    protected function jsonResponse(Response $response): array
    {
        return [$response->getStatusCode(), json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR)];
    }

    /** @return array<mixed> */
    protected function arrayValue(mixed $value): array
    {
        if (!is_array($value)) {
            self::fail('The controller returned a value that is not an array.');
        }
        return $value;
    }

    protected function logs(): string
    {
        $text = '';
        foreach (glob($this->root . '/log_dir/*.log') ?: [] as $file) {
            $text .= (string) file_get_contents($file);
        }
        return $text;
    }

    /**
     * Updates the fixture configuration and invalidates connection readers.
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     */
    protected function changeConfig(\Closure $change): void
    {
        $result = $this->service(ConfigJsonStore::class)->mutate($this->root . '/config.json', $change)
            ->log($this->service(ResultHandler::class), __METHOD__);
        if ($result->isFailure()) {
            self::fail($result->getMessage());
        }
        $this->service(VersionedCache::class)->bump(CacheNamespace::CONFIG_CONNECTIONS)
            ->log($this->service(ResultHandler::class), __METHOD__);
        $this->service(ConfigSettingsHydrator::class)->hydrate($this->service(Config::class))
            ->log($this->service(ResultHandler::class), __METHOD__);
    }
}
