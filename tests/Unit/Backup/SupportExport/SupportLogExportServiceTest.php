<?php

declare(strict_types=1);

namespace Tests\Unit\Backup\SupportExport;

use App\Backup\SupportExport\SupportLogExportService;
use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\BootErrorLog;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\AddressRedactor;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The support-log artifact contains the useful global tails and nothing broader. */
final class SupportLogExportServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';
    private string $appLog = '';
    private string|false $previousDataDir = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = $this->createTemporaryDirectory('support-log-export');
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();

        mkdir($this->root . '/logs', 0777, true);
        mkdir($this->root . '/runtime', 0777, true);
        $this->appLog = $this->root . '/logs/app.log';
    }

    protected function tearDown(): void
    {
        if ($this->previousDataDir === false) {
            putenv(AppDataRoot::ENV_VAR);
        } else {
            putenv(AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        }
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    public function testItExportsTheAggregateAndFallbackLogsButNotIndividualLogs(): void
    {
        file_put_contents($this->appLog, "aggregate marker\n");
        file_put_contents($this->root . '/runtime/boot-error.log', "boot marker\n");
        file_put_contents($this->root . '/logs/task-99.log', "private task marker\n");

        $result = $this->service()->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $value = $result->getValue();
        self::assertStringEndsWith('.log.gz', $value['path']);
        $body = gzdecode((string) file_get_contents($value['path']));
        self::assertIsString($body);
        self::assertStringContainsString('aggregate marker', $body);
        self::assertStringContainsString('boot marker', $body);
        self::assertStringNotContainsString('private task marker', $body);
        self::assertStringContainsString('no database, rotated logs, process logs, or task logs', $body);
    }

    /** What people watched is in no support file, whatever the app has saved of it. */
    public function testASavedWatchHistoryIsNoPartOfTheExport(): void
    {
        file_put_contents($this->appLog, "aggregate marker\n");
        $save = AppDataRoot::watchHistoryDir() . '/watch-history-20261124-101112';
        mkdir($save, 0777, true);
        file_put_contents($save . '/manifest.json', '{"watch-history-marker":1}');
        file_put_contents($save . '/marks.jsonl.gz', (string) gzencode('watch-history-marker'));

        $result = $this->service()->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $archives = glob(AppDataRoot::supportExportDir() . '/*') ?: [];
        self::assertCount(1, $archives);
        $text = (string) gzdecode((string) file_get_contents($archives[0]));
        self::assertStringContainsString('aggregate marker', $text);
        self::assertStringNotContainsString('watch-history-marker', $text);
    }

    public function testItTailsTheAggregateLogAndReplacesItsPreviousArchive(): void
    {
        $discarded = 'oldest-line-that-must-be-truncated';
        file_put_contents(
            $this->appLog,
            $discarded . "\n" . str_repeat('x', SettingsRegistry::SUPPORT_LOG_EXPORT_APP_LIMIT_BYTES + 64),
        );
        $old = AppDataRoot::supportExportDir() . '/support-logs_old.log.gz';
        mkdir(dirname($old), 0777, true);
        file_put_contents($old, 'old');

        $result = $this->service()->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $value = $result->getValue();
        self::assertSame(SettingsRegistry::SUPPORT_LOG_EXPORT_APP_LIMIT_BYTES, $value['app_bytes']);
        self::assertFileDoesNotExist($old);
        $body = gzdecode((string) file_get_contents($value['path']));
        self::assertIsString($body);
        self::assertStringNotContainsString($discarded, $body);
        self::assertStringContainsString('last 20971520 of', $body);
    }

    #[WithoutErrorHandler]
    public function testAFileBlockingTheExportDirectoryReturnsAFailureWithoutAWarning(): void
    {
        $directory = AppDataRoot::supportExportDir();
        if (!is_dir(dirname($directory))) {
            mkdir(dirname($directory), 0777, true);
        }
        file_put_contents($directory, 'blocking fixture');
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            if ((error_reporting() & $severity) !== 0) {
                $warnings[] = $message;
            }

            return true;
        });

        try {
            $result = $this->service()->createExport();
        } finally {
            restore_error_handler();
        }

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame('Failed to create the support export folder: ' . PathNormalizer::forDisplay($directory), $result->getMessage());
        self::assertSame('SupportLogExportService', $result->getCategory());
        self::assertSame('blocking fixture', file_get_contents($directory));
        self::assertSame([], $warnings);
    }

    /**
     * A stored key, token, or notification secret that a log line repeats without the shape of a
     * credential leaves the archive, and the log on disk keeps it. Every value is a made-up stand-in.
     */
    public function testAStoredSecretWithoutAShapeLeavesTheArchive(): void
    {
        $bazarrKey = '0f1e2d3c4b5a69788796a5b4c3d2e1f0';
        $apiToken = 'standInApiToken0123456789abcdefABCDEF';
        $webhookToken = 'StandInWebhookToken_0123456789abcdefghijABCDEFGHIJ';
        $db = $this->storedSecretsDatabase($bazarrKey, $apiToken, $webhookToken);
        $text = "Bazarr refused the settings (HTTP 406): auth.apikey $bazarrKey, webhook password $apiToken.\n"
            . 'Discord refused {"path":"api\/webhooks\/112233445566778899\/' . $webhookToken . "\"}\n";
        file_put_contents($this->appLog, $text);
        file_put_contents($this->root . '/runtime/boot-error.log', 'Boot saw ' . rawurlencode($apiToken) . "\n");

        $result = $this->service($db)->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $body = (string) gzdecode((string) file_get_contents($result->getValue()['path']));
        foreach ([$bazarrKey, $apiToken, $webhookToken] as $secret) {
            self::assertFalse(str_contains($body, $secret), 'The archive holds a stored secret.');
        }
        self::assertStringContainsString('auth.apikey [redacted], webhook password [redacted].', $body);
        self::assertStringContainsString('Boot saw [redacted]', $body);
        self::assertTrue($result->getValue()['stored_secrets_read']);
        self::assertSame($text, file_get_contents($this->appLog));
        $db->close();
    }

    /**
     * The Mercure keys in config.json and the Plex provider's secret in its key file leave the archive
     * too, although no database row holds them. Every value is a made-up stand-in.
     */
    public function testASecretTheDataRootKeepsInAFileLeavesTheArchive(): void
    {
        $publisher = 'StandInPublisherJwtKey0123456789abcdefABCDEF+/ghij';
        $providerSecret = 'StandInProviderSecret_0123456789abcdefghijk';
        file_put_contents($this->root . '/config.json', json_encode(['global_config' => ['mercure_publisher_jwt_key' => $publisher]], JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/runtime/plex-provider.json', json_encode(['secret' => $providerSecret, 'signing_key' => str_repeat('5a', 32)], JSON_THROW_ON_ERROR));
        file_put_contents($this->appLog, "The hub refused the key $publisher.\nPlex asked /provider/$providerSecret/library/metadata.\n");

        $result = $this->service()->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $body = (string) gzdecode((string) file_get_contents($result->getValue()['path']));
        self::assertStringNotContainsString($publisher, $body);
        self::assertStringNotContainsString($providerSecret, $body);
        self::assertStringContainsString('The hub refused the key [redacted].', $body);
        self::assertStringContainsString('Plex asked /provider/[redacted]/library/metadata.', $body);
    }

    /**
     * A metadata provider's login token that runtime.db keeps leaves the archive too, although it is no
     * JWT that the shapes take out, and so does the start of a stored key that a log line cut short
     * with "...". Every value is a made-up stand-in.
     */
    public function testALoginTokenAndAKeyCutShortLeaveTheArchive(): void
    {
        $bazarrKey = '0f1e2d3c4b5a69788796a5b4c3d2e1f0';
        $db = $this->storedSecretsDatabase($bazarrKey, 'standInApiToken0123456789abcdefABCDEF', 'StandInWebhookToken_0123456789abcdefghijABCDEFGHIJ');
        $db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $db->exec('CREATE TABLE runtime.metadataprovider_tokens (service TEXT, key_hash TEXT, token TEXT NOT NULL, issued_at TEXT, expires_at TEXT)');
        $login = 'StandInOpaqueLoginToken0123456789abcdef';
        $db->exec("INSERT INTO runtime.metadataprovider_tokens VALUES ('tvdb', 'h', '$login', '', '')");
        file_put_contents($this->appLog, "TheTVDB answered for token $login.\nBazarr said: auth.apikey " . substr($bazarrKey, 0, 20) . "...\n");

        $result = $this->service($db)->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $body = (string) gzdecode((string) file_get_contents($result->getValue()['path']));
        self::assertStringContainsString('TheTVDB answered for token [redacted].', $body);
        self::assertStringContainsString('Bazarr said: auth.apikey [redacted]...', $body);
        self::assertTrue($result->getValue()['stored_secrets_read']);
        $db->close();
    }

    /**
     * When the stored secrets cannot be read, the archive is still written, because a broken database
     * is when the logs are needed most, and its header and the result say that only shapes were removed.
     */
    public function testAnUnreadableDatabaseStillGivesTheArchiveAndSaysSo(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE connections (name TEXT)');
        file_put_contents($this->appLog, "aggregate marker\n");

        $result = $this->service($db)->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->getValue()['stored_secrets_read']);
        $body = (string) gzdecode((string) file_get_contents($result->getValue()['path']));
        self::assertStringContainsString('aggregate marker', $body);
        self::assertStringContainsString(SupportLogExportService::UNREAD_SECRETS_NOTE, $body);
        $db->close();
    }

    private function service(?SqliteConnection $db = null): SupportLogExportService
    {
        $config = self::createStub(Config::class);
        $config->method('getMainLogFile')->willReturn($this->appLog);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db ?? new SqliteConnection(':memory:'));

        return new SupportLogExportService(
            $config,
            new BootErrorLog(),
            self::createStub(LoggerInterface::class),
            new AddressRedactor(),
            $library,
        );
    }

    /** A database with one stored connection key, one API token, and one Discord address, all stand-ins. */
    private function storedSecretsDatabase(string $connectionKey, string $apiToken, string $webhookToken): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec("CREATE TABLE connections (api_key TEXT NOT NULL DEFAULT '')");
        $db->exec('CREATE TABLE api_tokens (token TEXT NOT NULL)');
        $db->exec("CREATE TABLE notification_targets (secrets_json TEXT NOT NULL DEFAULT '{}')");
        $db->exec("INSERT INTO connections (api_key) VALUES ('$connectionKey')");
        $db->exec("INSERT INTO api_tokens (token) VALUES ('$apiToken')");
        $url = 'https://discord.example.test/api/webhooks/112233445566778899/' . $webhookToken;
        $db->exec("INSERT INTO notification_targets (secrets_json) VALUES ('" . json_encode(['url' => $url], JSON_UNESCAPED_SLASHES) . "')");

        return $db;
    }

    /** A log written before the logger redacted addresses still leaves the machine without them. */
    public function testAddressesInAnOlderLogAreRedactedInTheExport(): void
    {
        $text = "Sign-in succeeded for \"owner\" from 203.0.113.9.\n"
            . "GET http://media.owner-family.net:8989/api/v3/system/status\n"
            . "Sign-in failed from 198.51.100.77 for \"admin\".\n"
            . "Sign-in locked for 198.51.100.77 after 5 failed sign-in attempts.\n"
            . "Opened /home/owner/Videos/a.mkv\n";
        file_put_contents($this->appLog, $text);

        $result = $this->service()->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $body = (string) gzdecode((string) file_get_contents($result->getValue()['path']));
        self::assertStringContainsString('from 203.*.*.9.', $body);
        self::assertStringContainsString('GET http://[host]:8989/api/v3/system/status', $body);
        self::assertStringContainsString('Sign-in failed from [address 1] for', $body);
        self::assertStringContainsString('Sign-in locked for [address 1] after', $body);
        self::assertStringNotContainsString('198.51.100.77', $body);
        self::assertStringContainsString('/home/[user]/Videos/a.mkv', $body);
        self::assertStringNotContainsString('owner-family', $body);
        self::assertSame($text, file_get_contents($this->appLog));
    }

    public function testExportedLogTextIsRedactedWithoutChangingEitherSource(): void
    {
        $secrets = ['wo75-log-bearer', 'd283NTpsb2c=', 'wo75-log-api-key', 'wo75-log-plex-token',
            'wo75-log-query-key', 'wo75-log-query-token', 'wo75-log-password'];
        $text = "diagnostic-log-marker\nAuthorization: Bearer wo75-log-bearer\n"
            . "Authorization: Basic d283NTpsb2c=\nX-Api-Key: wo75-log-api-key\nX-Plex-Token: wo75-log-plex-token\n"
            . "https://operator:wo75-log-password@host/api?apikey=wo75-log-query-key&token=wo75-log-query-token&page=2\n";
        $bootPath = $this->root . '/runtime/boot-error.log';
        file_put_contents($this->appLog, $text);
        file_put_contents($bootPath, $text);

        $result = $this->service()->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $body = gzdecode((string) file_get_contents($result->getValue()['path']));
        self::assertIsString($body);
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $body);
        }
        self::assertSame(2, substr_count($body, 'diagnostic-log-marker'));
        self::assertSame(2, substr_count($body, 'operator:[redacted]@host'));
        self::assertSame(2, substr_count($body, 'page=2'));
        self::assertSame($text, file_get_contents($this->appLog));
        self::assertSame($text, file_get_contents($bootPath));
    }


    /** A tail that starts inside a line drops that line, because half an address is recognized by nothing. */
    public function testATailStartsWithAWholeLine(): void
    {
        $address = '2a02:1234:5678:9abc:def0:1234:5678:9abc';
        $rest = str_repeat("line\n", intdiv(SettingsRegistry::SUPPORT_LOG_EXPORT_APP_LIMIT_BYTES, 5));
        $cut = strlen($rest) - SettingsRegistry::SUPPORT_LOG_EXPORT_APP_LIMIT_BYTES + strlen(' refused.' . "\n") + 25;
        file_put_contents($this->appLog, 'API token refused from ' . $address . " refused.\n" . substr($rest, $cut));

        $result = $this->service()->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $body = (string) gzdecode((string) file_get_contents($result->getValue()['path']));
        self::assertStringNotContainsString('5678:9abc', $body);
        self::assertStringContainsString("line\n", $body);
    }
}
