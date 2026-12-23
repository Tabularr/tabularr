<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\DatabaseCompaction;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\BootError;
use App\Web\Api\HeldCalls\HeldCallClasses;
use App\Web\Http\Request;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A trigger's call that arrives while a package replaces the program, through the real kernel.
 *
 * pacman removes the old files before it writes the new ones, so for some seconds the web worker has
 * only what it holds in memory. A class it would load for the first time then ends the request with an
 * error, and the webhook is lost, because Sonarr and the others send one once.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class KernelHeldCallTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('held-call');
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
    }

    protected function tearDown(): void
    {
        BootError::setStderrSink(null);
        putenv(BackgroundSupervisor::DISABLED_ENV);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>}> the settings of config.json and the call's headers */
    public static function calls(): iterable
    {
        yield 'as installed' => [[], ['Host' => '192.168.1.56:7676']];
        yield 'with sign-in on' => [['security_authentication_method' => 'forms'], ['Host' => '192.168.1.56:7676']];
        yield 'from the local network alone, through a trusted proxy over HTTPS' => [
            ['security_network_access' => 'local_only', 'security_trusted_proxies' => '192.168.1.0/24'],
            ['Host' => '192.168.1.56:7676', 'X-Forwarded-For' => '192.168.1.7', 'X-Forwarded-Proto' => 'https'],
        ];
        yield 'under a name Tabularr does not know, with a token it does' => [[], ['Host' => 'tabularr:7676']];
    }

    /**
     * The worker's first request of all can be the webhook, so its start loads what keeping it takes.
     *
     * @param array<string, string> $settings
     * @param array<string, string> $headers
     */
    #[DataProvider('calls')]
    public function testAWorkerThatNeverServedARequestKeepsAWebhookWithoutReadingAFileOfTheProgram(array $settings, array $headers): void
    {
        $document = self::assertSucceeded((new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template'));
        $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
        mkdir($this->root . '/databases');
        file_put_contents($this->root . '/config.json', json_encode([...$document, 'libraries' => [], 'connections' => [], 'global_config' => [...$global, 'db_dir' => $this->root . '/databases', ...$settings]], JSON_THROW_ON_ERROR));
        $kernel = new WebKernel();
        $kernel->warmRuntimeBootstrap();
        HeldCallClasses::load();
        $token = 'tbr_kernel_held_call';
        $db = new SqliteConnection($this->root . '/databases/tabularr.db');
        $db->exec("INSERT INTO api_tokens (label, token, scopes) VALUES ('held', '" . $token . "', 'triggers:fire')");
        $db->close();
        $lock = fopen(AppDataRoot::runtimeDir() . '/' . DatabaseCompaction::FILE_NAME, 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));

        foreach ($headers as $name => $value) {
            $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $request = new Request('POST', '/hooks/triggers/5be08c21d9f84a7a8e0f3c6d2b1a9e47/sonarr', [], [
            ...$headers,
            'Authorization' => 'Bearer ' . $token,
            'Content-Type' => 'application/json',
        ]);
        $loaded = get_included_files();
        $response = $kernel->handle($request);
        ob_start();
        $kernel->send($request, $response);
        ob_end_clean();
        $late = array_diff(get_included_files(), $loaded);
        flock($lock, LOCK_UN);
        fclose($lock);

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertStringContainsString('"held":true', str_replace(' ', '', $response->getBody()));
        self::assertSame([], array_values($late), 'The worker loads these only now, when the package has removed them. Name them in HeldCallClasses.');
    }
}
