<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\BootError;
use App\Web\Http\Request;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * One kernel serves several browsers in turn, as one FrankenPHP worker does, and each page is
 * written in the language of the request that asked for it.
 *
 * The kernel, its container and its view renderer all outlive each handle() here, so a language
 * kept on any of them shows up on the next request. Separate processes keep the data root out
 * of the rest of the run.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[RequiresPhpExtension('intl')]
final class BrowserLanguageAcrossRequestsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string GERMAN = '/^\d{2}\.\d{2}\.\d{4}, \d{2}:\d{2}$/u';
    private const string FRENCH = '/^\d{1,2} \p{L}+\.? \d{4}, \d{2}:\d{2}$/u';
    private const string AMERICAN = '/^\p{L}{3} \d{1,2}, \d{4}, \d{1,2}:\d{2}\s(AM|PM)$/u';

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('browser-language');
        foreach (['log', 'db'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        // A served request launches the background runner, which would inherit the pipe this
        // separate process reports through and hold the run open.
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        \Locale::setDefault('en_US');
        $this->writeConfig();
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        BootError::setStderrSink(null);
        putenv(BackgroundSupervisor::DISABLED_ENV);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    public function testEachRequestIsWrittenInItsOwnBrowsersLanguage(): void
    {
        $kernel = $this->bootWithLocalFormat();

        self::assertMatchesRegularExpression(self::GERMAN, $this->eventTime($kernel, 'de-DE,de;q=0.9'));
        self::assertMatchesRegularExpression(self::FRENCH, $this->eventTime($kernel, 'fr-FR'));
        self::assertMatchesRegularExpression(self::AMERICAN, $this->eventTime($kernel, null), 'A request with no header took the last browser\'s language.');
        self::assertMatchesRegularExpression(self::GERMAN, $this->eventTime($kernel, 'de'));
        self::assertMatchesRegularExpression(self::AMERICAN, $this->eventTime($kernel, 'zz-QQ'), 'An unknown language took the last browser\'s language.');
        self::assertSame('en_US', \Locale::getDefault(), 'A request changed the locale of the whole process.');
    }

    private function bootWithLocalFormat(): WebKernel
    {
        $kernel = new WebKernel();
        $kernel->warmRuntimeBootstrap();
        $database = new SqliteConnection($this->root . '/db/tabularr.db');
        $insert = $database->prepare(
            "INSERT INTO app_settings (setting_key, setting_value, created_at, updated_at)
                  VALUES ('general.date_format', 'locale', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
             ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value",
        );
        self::assertNotFalse($insert);
        self::assertNotFalse($insert->execute());
        $database->close();

        return $kernel;
    }

    /** The visible time of the newest row on Events, which the kernel's own start wrote. */
    private function eventTime(WebKernel $kernel, ?string $acceptLanguage): string
    {
        $headers = $acceptLanguage === null ? [] : ['Accept-Language' => $acceptLanguage];
        $response = $kernel->handle(new Request('GET', '/settings/events/table', [], $headers));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, preg_match('~<time[^>]*>([^<]+)</time>~u', $response->getBody(), $match), 'No event time on the page.');

        return $match[1] ?? '';
    }

    private function writeConfig(): void
    {
        $template = (new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template');
        if ($template->isFailure()) {
            self::fail('The bundled config template is unreadable: ' . $template->getMessage());
        }

        $config = $template->getValue();
        $global = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
        $global['log_dir'] = $this->root . '/log';
        $global['db_dir'] = $this->root . '/db';
        $config['global_config'] = $global;
        $config['libraries'] = [];
        $config['connections'] = [];

        file_put_contents($this->root . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));
    }
}
