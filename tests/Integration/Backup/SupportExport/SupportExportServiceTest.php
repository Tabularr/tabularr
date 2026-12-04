<?php

declare(strict_types=1);

namespace Tests\Integration\Backup\SupportExport;

use App\Backup\SupportExport\SupportExportSanitizer;
use App\Backup\SupportExport\SupportExportService;
use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatement;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\AddressRedactor;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\GzipFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * End to end: from the live database to a gzipped file with no credentials in it.
 *
 * The redaction rules themselves are covered by {@see SupportExportSanitizerTest}; what
 * matters here is the orchestration around them. That the copy really is a copy, that
 * the delivered file is the sanitized one, and that the failure paths do not leave a
 * full-fidelity copy of the database lying in a directory whose entire promise is that
 * its contents are safe to send.
 */
final class SupportExportServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';
    private string $dbDir = '';
    private string|false $previousDataRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDataRoot = getenv(AppDataRoot::ENV_VAR);
        $this->root = $this->createTemporaryDirectory('support-svc') . '/support-svc';
        $this->dbDir = $this->root . '/databases';
        mkdir($this->dbDir, 0777, true);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataRoot === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataRoot);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /** Each copy of a database is the account's alone while it is still empty, before it holds a key. */
    public function testEachDatabaseCopyIsTheAccountsAloneBeforeItHoldsAByte(): void
    {
        $library = $this->library();
        $db = $library->getDb();
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->dbDir);
        self::assertTrue($runtime->ensureAttached($db)->isSuccess());
        $changes = [];
        $privateFiles = new PrivateDataFile(HostPlatform::Linux, static function (string $path, int $mode) use (&$changes): bool {
            clearstatcache(true, $path);
            $changes[] = [$mode, (int) filesize($path)];

            return true;
        });

        $result = $this->serviceFor($library, $privateFiles)->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[0600, 0], [0600, 0]], $changes);
    }

    /** Archive bytes omit credential rows and configuration snapshots, including freed overflow pages. */
    public function testDeliveredArchivesContainNoneOfTheSeededSecrets(): void
    {
        $library = $this->library();
        $db = $library->getDb();
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();
        $secrets = ['wo68-password-hash', 'wo68-api-key', 'wo68-token-one', 'wo68-token-two', 'wo68-config-jwt-key', 'wo68-settings-secret', 'wo68-file-only-secret'];
        $db->exec("INSERT INTO users (username, password_hash) VALUES ('probe', 'wo68-password-hash')");
        $db->exec("INSERT INTO connections (config_key, name, type, address, api_key) VALUES ('probe', 'diagnostic-library-marker', 'sonarr', 'localhost', 'wo68-api-key')");
        $db->exec("INSERT INTO api_tokens (label, token) VALUES ('one', 'wo68-token-one'), ('two', 'wo68-token-two')");
        $snapshot = json_encode(['padding' => str_repeat('x', 24000), 'mercure_publisher_jwt_key' => 'wo68-config-jwt-key'], JSON_THROW_ON_ERROR);
        $statement = $db->prepare('INSERT INTO system_backups (backup_name, backup_path, config_json, config_settings_json) VALUES (\'probe\', \'probe.db\', :config, :settings)');
        assert($statement !== false);
        $statement->bindValue(':config', $snapshot, SQLITE3_TEXT);
        $statement->bindValue(':settings', '{"secret":"wo68-settings-secret"}', SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
        file_put_contents($this->root . '/config.json', '{"password":"wo68-file-only-secret"}');
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->dbDir);
        $attached = $runtime->ensureAttached($db);
        self::assertTrue($attached->isSuccess(), $attached->getMessage());
        $db->exec("INSERT INTO runtime.job_logs (job_id, raw_output) VALUES (7, 'diagnostic-runtime-marker')");

        $result = $this->serviceFor($library)->createExport();
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $export = $result->getValue();
        $found = [];
        $markers = [];
        foreach (['path' => 'diagnostic-library-marker', 'tasks_path' => 'diagnostic-runtime-marker'] as $key => $marker) {
            $bytes = gzdecode((string) file_get_contents($export[$key]));
            self::assertIsString($bytes);
            $markers[] = str_contains($bytes, $marker);
            foreach ($secrets as $secret) {
                if (str_contains($bytes, $secret)) {
                    $found[] = $key . ':' . $secret;
                }
            }
        }
        self::assertSame([[], [true, true]], [$found, $markers]);
    }

    /**
     * A stored key, token, or notification secret that a message repeats without the shape of a
     * credential leaves neither file, wherever the message stands, and the live database keeps it.
     *
     * The Bazarr key is 32 hexadecimal characters with nothing around it that says it is a key,
     * which is how a refused settings change put one into an Events row before the refusal's
     * words were cleaned. Every value is a made-up stand-in.
     */
    public function testAStoredSecretWithoutAShapeLeavesNeitherFile(): void
    {
        $library = $this->library();
        $db = $library->getDb();
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->dbDir);
        self::assertTrue($runtime->ensureAttached($db)->isSuccess());

        $bazarrKey = '0f1e2d3c4b5a69788796a5b4c3d2e1f0';
        $apiToken = 'standInApiToken0123456789abcdefABCDEF';
        $webhookToken = 'StandInWebhookToken_0123456789abcdefghijABCDEFGHIJ';
        $signing = 'stand-in-signing-secret-42';
        $db->exec("INSERT INTO connections (config_key, name, type, address, api_key) VALUES ('bazarr', 'Bazarr', 'bazarr', 'localhost', '$bazarrKey')");
        $db->exec("INSERT INTO api_tokens (label, token) VALUES ('Bazarr webhook', '$apiToken')");
        $secretsJson = json_encode(['url' => 'https://discord.example.test/api/webhooks/112233445566778899/' . $webhookToken, 'signing' => $signing], JSON_THROW_ON_ERROR);
        $statement = $db->prepare("INSERT INTO notification_targets (name, kind, secrets_json) VALUES ('Discord', 'discord', :secrets)");
        self::assertNotFalse($statement);
        $statement->bindValue(':secrets', $secretsJson, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        $statement->close();

        $words = "Bazarr refused the settings (HTTP 406): auth.apikey $bazarrKey, webhook password $apiToken, "
            . "Discord path $webhookToken, signed with $signing.";
        $libraryMarker = 'diagnostic-library-words';
        $runtimeMarker = 'diagnostic-runtime-words';
        foreach ([
            ["INSERT INTO runtime.events (created_at, last_at, level, kind, message, origin, source_tag, pid, match_key)
              VALUES ('2026-11-30 12:00:00', '2026-11-30 12:00:00', 'warning', 'connection', :words, 'web', 'bazarr', 1, 'refusal')", $runtimeMarker . ' ' . $words],
            ["INSERT INTO jobs (task_key, error_message) VALUES ('0a1b2c3d', :words)", $libraryMarker . ' ' . $words],
            ["INSERT INTO app_settings (setting_key, setting_value) VALUES ('diagnostic.unlisted_message', :words)", $words],
        ] as [$sql, $value]) {
            $statement = $db->prepare($sql);
            self::assertNotFalse($statement);
            $statement->bindValue(':words', $value, SQLITE3_TEXT);
            self::assertNotFalse($statement->execute());
            $statement->close();
        }

        $result = $this->serviceFor($library)->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $found = [];
        foreach (['path' => $libraryMarker, 'tasks_path' => $runtimeMarker] as $key => $marker) {
            $bytes = gzdecode((string) file_get_contents($result->getValue()[$key]));
            self::assertIsString($bytes);
            if (!str_contains($bytes, $marker . ' Bazarr refused the settings (HTTP 406): auth.apikey [redacted]')) {
                $found[] = $key . ' lost the message around the key';
            }
            foreach (['bazarr key' => $bazarrKey, 'API token' => $apiToken, 'webhook token' => $webhookToken, 'signing secret' => $signing] as $name => $secret) {
                if (str_contains($bytes, $secret)) {
                    $found[] = $key . ' holds the ' . $name;
                }
            }
        }
        self::assertSame([], $found);
        self::assertSame($bazarrKey, $db->querySingle("SELECT api_key FROM connections WHERE config_key = 'bazarr'"));
        self::assertSame(1, $db->querySingle("SELECT count(*) FROM runtime.events WHERE instr(message, '$bazarrKey') > 0"));
    }

    /**
     * The Mercure keys in config.json and the Plex provider's secret in its key file leave both files,
     * wherever a message repeats them, although no table holds them. Every value is a made-up stand-in.
     */
    public function testASecretTheDataRootKeepsInAFileLeavesNeitherFile(): void
    {
        $library = $this->library();
        $db = $library->getDb();
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->dbDir);
        self::assertTrue($runtime->ensureAttached($db)->isSuccess());

        $subscriber = 'StandInSubscriberJwtKey0123456789abcdefABCDEF+/gh';
        $providerSecret = 'StandInProviderSecret_0123456789abcdefghijk';
        file_put_contents($this->root . '/config.json', json_encode(['global_config' => ['mercure_subscriber_jwt_key' => $subscriber]], JSON_THROW_ON_ERROR));
        @mkdir($this->root . '/runtime', 0777, true);
        file_put_contents($this->root . '/runtime/plex-provider.json', json_encode(['secret' => $providerSecret, 'signing_key' => str_repeat('5a', 32)], JSON_THROW_ON_ERROR));

        $words = "The hub refused the key $subscriber, and Plex asked /provider/$providerSecret/library.";
        foreach ([
            "INSERT INTO runtime.events (created_at, last_at, level, kind, message, origin, source_tag, pid, match_key)
              VALUES ('2026-12-01 12:00:00', '2026-12-01 12:00:00', 'warning', 'connection', :words, 'web', 'plex', 1, 'refusal')",
            "INSERT INTO jobs (task_key, error_message) VALUES ('0a1b2c3d', :words)",
        ] as $sql) {
            $statement = $db->prepare($sql);
            self::assertNotFalse($statement);
            $statement->bindValue(':words', $words, SQLITE3_TEXT);
            self::assertNotFalse($statement->execute());
            $statement->close();
        }

        $result = $this->serviceFor($library)->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $found = [];
        foreach (['path', 'tasks_path'] as $key) {
            $bytes = gzdecode((string) file_get_contents($result->getValue()[$key]));
            self::assertIsString($bytes);
            if (!str_contains($bytes, 'The hub refused the key [redacted], and Plex asked /provider/[redacted]/library.')) {
                $found[] = $key . ' lost the message around the secrets';
            }
            foreach (['Mercure key' => $subscriber, 'provider secret' => $providerSecret] as $name => $secret) {
                if (str_contains($bytes, $secret)) {
                    $found[] = $key . ' holds the ' . $name;
                }
            }
        }
        self::assertSame([], $found);
    }

    /**
     * A metadata provider's login token, which runtime.db keeps, leaves the library file too, where a
     * task's error repeats it, although the token is no JWT that the shapes take out. The value is a
     * made-up stand-in.
     */
    public function testALoginTokenLeavesTheLibraryFileToo(): void
    {
        $library = $this->library();
        $db = $library->getDb();
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->dbDir);
        self::assertTrue($runtime->ensureAttached($db)->isSuccess());
        $login = 'StandInOpaqueLoginToken0123456789abcdef';
        $db->exec("INSERT INTO runtime.metadataprovider_tokens (service, key_hash, token, issued_at, expires_at) VALUES ('tvdb', 'h', '$login', '', '')");
        $db->exec("INSERT INTO jobs (task_key, error_message) VALUES ('0a1b2c3d', 'TheTVDB refused token $login.')");

        $result = $this->serviceFor($library)->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $bytes = gzdecode((string) file_get_contents($result->getValue()['path']));
        self::assertIsString($bytes);
        self::assertStringNotContainsString($login, $bytes);
        self::assertStringContainsString('TheTVDB refused token [redacted].', $bytes);
    }

    /**
     * The copy's pages hold no cleared snapshot in their unused space, and the live
     * connection keeps its own `secure_delete` setting.
     *
     * Hundreds of mid-sized snapshots make the copy grow its tree through page splits, which
     * is what left earlier rows in a finished page. The setting starts off because Debian's and
     * Ubuntu's SQLite starts with it on, where a setting that leaked would look kept.
     */
    public function testTheArchiveHoldsNoClearedSnapshotInItsUnusedPageSpace(): void
    {
        $library = $this->library();
        $db = $library->getDb();
        self::assertSame(0, $db->querySingle('PRAGMA main.secure_delete = 0'));
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();
        $statement = $db->prepare('INSERT INTO system_backups (backup_name, backup_path, config_json, config_settings_json) VALUES (:name, :path, :config, :settings)');
        assert($statement !== false);
        for ($i = 0; $i < 300; $i++) {
            $statement->bindValue(':name', 'probe-' . $i, SQLITE3_TEXT);
            $statement->bindValue(':path', 'probe-' . $i . '.db', SQLITE3_TEXT);
            $statement->bindValue(':config', json_encode(['padding' => str_repeat('x', 1000), 'mercure_publisher_jwt_key' => 'k8-slack-sentinel-' . $i], JSON_THROW_ON_ERROR), SQLITE3_TEXT);
            $statement->bindValue(':settings', '{"secret":"k8-slack-settings-' . $i . '"}', SQLITE3_TEXT);
            $statement->execute();
            $statement->reset();
        }
        $statement->close();

        $result = $this->serviceFor($library)->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $bytes = gzdecode((string) file_get_contents($result->getValue()['path']));
        self::assertIsString($bytes);
        self::assertSame([0, 0], [substr_count($bytes, 'k8-slack-sentinel-'), substr_count($bytes, 'k8-slack-settings-')]);
        self::assertSame(0, $db->querySingle('PRAGMA main.secure_delete'));
    }

    /** Failed redaction removes the working copy before returning a database failure. */
    public function testFailedSanitizationRemovesTheCredentialCopy(): void
    {
        $library = $this->library();
        $library->getDb()->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY)');
        $service = $this->serviceFor($library);
        $result = $service->createExport();

        self::assertSame([true, []], [$result->isDatabaseFailure(), glob($service->getExportDir() . '/*')]);
    }

    /** A transaction blocks VACUUM INTO and leaves no export artifacts. */
    public function testAnOpenTransactionRefusesTheCopyAndLeavesNoScratch(): void
    {
        $library = $this->library();
        $library->getDb()->exec('BEGIN');
        try {
            $service = $this->serviceFor($library);
            $result = $service->createExport();
            self::assertSame([true, []], [$result->isDatabaseFailure(), glob($service->getExportDir() . '/*')]);
        } finally {
            $library->getDb()->exec('ROLLBACK');
        }
    }

    /** Failed runtime redaction drops that copy and retains the library archive. */
    public function testFailedRuntimeSanitizationKeepsOnlyTheLibraryArchive(): void
    {
        $library = $this->library();
        $db = $library->getDb();
        $statement = $db->prepare('ATTACH DATABASE :path AS runtime');
        assert($statement !== false);
        $statement->bindValue(':path', $this->dbDir . '/runtime.db', SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
        $db->exec('CREATE TABLE runtime.connections (id INTEGER PRIMARY KEY)');
        $service = $this->serviceFor($library);
        $result = $service->createExport();
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $export = $result->getValue();
        self::assertSame(['', 0, [$export['path']]], [$export['tasks_path'], $export['tasks_size_bytes'], glob($service->getExportDir() . '/*')]);
    }

    /** A failed text rewrite discards the runtime export and preserves the source records. */
    public function testFailedTextRedactionDropsTheRuntimeCopyWithoutChangingTheSource(): void
    {
        $library = $this->library();
        $db = $library->getDb();
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->dbDir);
        $attached = $runtime->ensureAttached($db);
        self::assertTrue($attached->isSuccess(), $attached->getMessage());
        $db->exec('CREATE TABLE runtime.diagnostic_headers (value TEXT UNIQUE)');
        $db->exec("INSERT INTO runtime.diagnostic_headers VALUES
            ('Authorization: Bearer wo75-first'), ('Authorization: Bearer wo75-second')");
        $service = $this->serviceFor($library);

        $result = $service->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $export = $result->getValue();
        self::assertSame(['', 0, [$export['path']]], [
            $export['tasks_path'], $export['tasks_size_bytes'], glob($service->getExportDir() . '/*'),
        ]);
        self::assertSame(2, $db->querySingle("SELECT COUNT(*) FROM runtime.diagnostic_headers WHERE value LIKE '%wo75-%'"));
    }

    /** A refused runtime copy records both diagnostics and preserves the completed library export. */
    public function testRuntimeCopyFailureKeepsTheLibraryArchive(): void
    {
        $path = $this->dbDir . '/copy-failure.db';
        $db = new class ($path) extends SqliteConnection {
            public function prepare(string $query): SqliteStatement|false
            {
                return str_starts_with($query, 'VACUUM "runtime"') ? false : parent::prepare($query);
            }
        };
        $db->exec('ATTACH DATABASE \':memory:\' AS runtime');
        $db->exec('CREATE TABLE runtime.logs (line TEXT)');
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db);
        $library->method('getDatabasePath')->willReturn($path);
        $warnings = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('warning')->willReturnCallback(
            static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            },
        );
        $service = new SupportExportService($library, new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()), new ByteFormatter(), $logger);
        try {
            $result = $service->createExport();
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $export = $result->getValue();
            self::assertSame([
                '',
                [$export['path']],
                ['Could not prepare the database copy: not an error', 'Could not copy the runtime database, so the support export will not include task logs: not an error'],
            ], [$export['tasks_path'], glob($service->getExportDir() . '/*'), $warnings]);
        } finally {
            $db->close();
        }
    }

    /** Compression failure still delivers the sanitized bytes through the uncompressed fallback. */
    public function testCompressionFailureFallsBackToTheSanitizedFile(): void
    {
        $working = $this->createTemporaryFile('export-compress', 'copy.tmp');
        file_put_contents($working, 'sanitized diagnostic bytes');
        $target = dirname($working) . '/export.db';
        mkdir($target . GzipFile::SUFFIX);
        $method = new \ReflectionMethod(SupportExportService::class, 'compress');
        $placed = $method->invoke($this->serviceFor($this->library()), $working, $target);

        self::assertSame([$target, 'sanitized diagnostic bytes', false, []], [$placed, file_get_contents($target), is_file($working), glob(dirname($working) . '/*.tmp')]);
    }

    /** A blocked compressed target and fallback target return no completed artifact. */
    public function testCompressionAndPlacementFailureReturnsNoArtifact(): void
    {
        $working = $this->createTemporaryFile('export-place', 'copy.tmp');
        file_put_contents($working, 'sanitized diagnostic bytes');
        $target = dirname($working) . '/export.db';
        mkdir($target);
        mkdir($target . GzipFile::SUFFIX);
        $method = new \ReflectionMethod(SupportExportService::class, 'compress');
        self::assertSame('', $method->invoke($this->serviceFor($this->library()), $working, $target));
    }

    /** Exports use the supplied temporary database and the real sanitizer. */
    private function serviceFor(MainDatabase $library, ?PrivateDataFile $privateFiles = null): SupportExportService
    {
        return new SupportExportService($library, new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()), new ByteFormatter(), self::createStub(LoggerInterface::class), $privateFiles ?? new PrivateDataFile());
    }

    public function testBothArchiveFormatsArePrunedWhileBothNewExportsAreKept(): void
    {
        $service = $this->service();
        $dir = $service->getExportDir();
        mkdir($dir, 0777, true);
        $oldPaths = [$dir . '/support-export_old.db', $dir . '/support-export_old_runtime.db.gz'];
        foreach ($oldPaths as $path) {
            file_put_contents($path, 'old export');
        }
        $unrelated = $dir . '/operator-notes.txt';
        file_put_contents($unrelated, 'retain');

        $result = $service->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $export = $result->getValue();
        foreach ($oldPaths as $path) {
            self::assertFileDoesNotExist($path);
        }
        self::assertFileExists($export['path']);
        self::assertFileExists($export['tasks_path']);
        self::assertSame(filesize($export['path']), $export['size_bytes']);
        self::assertSame(filesize($export['tasks_path']), $export['tasks_size_bytes']);
        self::assertSame('retain', file_get_contents($unrelated));
    }

    public function testABlockedExportDirectoryProducesNoArtifact(): void
    {
        $service = $this->service();
        $dir = $service->getExportDir();
        file_put_contents($dir, 'blocked');

        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $result = $service->createExport();
        } finally {
            restore_error_handler();
        }

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame('blocked', file_get_contents($dir));
    }

    public function testItWritesACompressedExportWithNoCredentialsInIt(): void
    {
        $service = $this->service();

        $result = $service->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $value = $result->getValue();

        self::assertTrue($value['compressed']);
        self::assertStringEndsWith('.db' . GzipFile::SUFFIX, $value['path']);
        self::assertFileExists($value['path']);
        self::assertGreaterThan(0, $value['size_bytes']);

        // The delivered artifact, unpacked and inspected, not the working copy.
        $unpacked = $this->root . '/unpacked.db';
        self::assertTrue(GzipFile::decompress($value['path'], $unpacked));

        $db = new SqliteConnection($unpacked, SQLITE3_OPEN_READONLY);
        self::assertSame('', $db->querySingle("SELECT api_key FROM connections WHERE config_key = 'sonarr'"));
        // …and the library data is still there, or there was no point sending it.
        self::assertSame('Sonarr Main', $db->querySingle("SELECT name FROM connections WHERE config_key = 'sonarr'"));
        $db->close();

        self::assertStringNotContainsString(
            'sonarr-api-key-abcdef',
            (string) file_get_contents($unpacked),
        );
    }

    /**
     * The task logs are the half a support request is usually about, and they live in a
     * second database that `VACUUM INTO` on `main` does not copy.
     */
    public function testItAlsoExportsTheTaskLogDatabase(): void
    {
        $service = $this->service();

        $result = $service->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $tasksPath = $result->getValue()['tasks_path'];

        self::assertNotSame('', $tasksPath, 'The export left out the task log database.');
        self::assertFileExists($tasksPath);
        self::assertStringEndsWith('_runtime.db' . GzipFile::SUFFIX, $tasksPath);
        self::assertGreaterThan(0, $result->getValue()['tasks_size_bytes']);

        $unpacked = $this->root . '/unpacked-runtime.db';
        self::assertTrue(GzipFile::decompress($tasksPath, $unpacked));

        // The rows have to be in it, not merely the schema: a copy of the wrong database
        // would still decompress and still have tables.
        $db = new SqliteConnection($unpacked, SQLITE3_OPEN_READONLY);
        self::assertSame('a line of task output', $db->querySingle('SELECT raw_output FROM job_logs WHERE job_id = 7'));
        $db->close();
    }

    /**
     * A connection without runtime.db attached still produces the library export.
     *
     * The small file must never be able to cost the user the big one. By the time it is
     * copied, minutes of `VACUUM INTO` have already been spent on the artifact they asked
     * for.
     */
    public function testAMissingRuntimeDatabaseStillProducesTheLibraryExport(): void
    {
        $service = $this->service(withRuntimeDatabase: false);

        $result = $service->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('', $result->getValue()['tasks_path']);
        self::assertSame(0, $result->getValue()['tasks_size_bytes']);
        self::assertFileExists($result->getValue()['path']);
    }

    /** The live database must come through untouched. This is a copy, not a migration. */
    public function testTheLiveDatabaseKeepsItsCredentials(): void
    {
        $service = $this->service();

        self::assertTrue($service->createExport()->isSuccess());

        $live = new SqliteConnection($this->dbDir . '/' . MainDatabase::DEFAULT_FILE_NAME, SQLITE3_OPEN_READONLY);
        self::assertSame(
            'sonarr-api-key-abcdef',
            $live->querySingle("SELECT api_key FROM connections WHERE config_key = 'sonarr'"),
        );
        $live->close();
    }

    /** Nothing but the finished export is left behind. A stray working file is a full copy. */
    public function testItLeavesNoWorkingFilesBehind(): void
    {
        $service = $this->service();
        $result = $service->createExport();
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $leftovers = array_values(array_diff(
            scandir($service->getExportDir()) ?: [],
            ['.', '..', basename($result->getValue()['path']), basename($result->getValue()['tasks_path'])],
        ));

        self::assertSame([], $leftovers, 'The export directory holds files other than the export.');
    }

    /**
     * An export is the size of the whole database, so a directory quietly collecting them
     * is a disk-space bug on exactly the libraries that produce the biggest files.
     */
    public function testASecondExportReplacesTheFirst(): void
    {
        $service = $this->service();

        $first = $service->createExport();
        self::assertTrue($first->isSuccess(), $first->getMessage());
        $firstPath = $first->getValue()['path'];

        // The name carries a whole-second timestamp; without this the second export would
        // reuse the first one's name and "replaced" would be indistinguishable from
        // "overwritten in place".
        sleep(1);

        $second = $service->createExport();
        self::assertTrue($second->isSuccess(), $second->getMessage());
        $secondPath = $second->getValue()['path'];

        self::assertNotSame($firstPath, $secondPath);
        self::assertFileDoesNotExist($firstPath);
        self::assertFileExists($secondPath);

        // Both halves are pruned, and, the trap the prune's keep-list exists for, the
        // run must not delete the task export it has just written.
        self::assertFileDoesNotExist($first->getValue()['tasks_path']);
        self::assertFileExists($second->getValue()['tasks_path']);
    }

    /**
     * A run killed part-way leaves a working file the size of the database, and the next
     * run is the only thing that ever collects it. The sweep matches `*.tmp`, so every
     * transient name has to END in that, including the compression target, which is the
     * slowest step and therefore the likeliest to be interrupted. Naming it `<…>.tmp.gz`
     * (the obvious spelling) would leave gigabytes stranded forever.
     */
    public function testAKilledRunsWorkingFilesAreCollectedByTheNextRun(): void
    {
        $service = $this->service();
        $dir = $service->getExportDir();
        mkdir($dir, 0777, true);

        // Every shape a killed run can leave behind: the database copy, the deflate
        // target, and the journal SQLite writes beside the copy while it is redacted.
        $stranded = [
            $dir . '/support-export_v1_20260101_000000.db.abcd1234.tmp',
            $dir . '/support-export_v1_20260101_000000.db.gz.abcd1234.tmp',
            $dir . '/support-export_v1_20260101_000000.db.abcd1234.tmp-journal',
        ];
        foreach ($stranded as $path) {
            file_put_contents($path, 'stranded');
        }

        self::assertTrue($service->createExport()->isSuccess());

        foreach ($stranded as $path) {
            self::assertFileDoesNotExist($path, 'A working file survived the next run: ' . basename($path));
        }
    }

    /**
     * The export directory is NOT the backup directory, and that separation is load
     * bearing: BackupService adopts loose database files it finds in the backup directory
     * into `system_backups`, and restoring an adopted support export would blank every
     * credential on the installation.
     */
    public function testTheExportDirectoryIsSeparateFromTheBackupDirectory(): void
    {
        $service = $this->service();

        self::assertSame($this->root . '/support', $service->getExportDir());
        self::assertNotSame($this->root . '/backups', $service->getExportDir());
    }

    /**
     * @param bool $withRuntimeDatabase Attach runtime.db, as a booted app always has it. Off
     * for the tests that assert the library-only fallback.
     */
    private function service(bool $withRuntimeDatabase = true): SupportExportService
    {
        $library = $this->library();
        $db = $library->getDb();
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();
        $db->exec(
            "INSERT INTO connections (config_key, name, type, address, api_key)
             VALUES ('sonarr', 'Sonarr Main', 'sonarr', '192.168.1.10', 'sonarr-api-key-abcdef')",
        );

        if ($withRuntimeDatabase) {
            $tasks = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->dbDir);
            self::assertTrue($tasks->ensureAttached($db)->isSuccess());
            $db->exec("INSERT INTO \"runtime\".\"job_logs\" (job_id, raw_output) VALUES (7, 'a line of task output')");
        }

        return new SupportExportService(
            $library,
            new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()),
            new ByteFormatter(),
            self::createStub(LoggerInterface::class),
        );
    }

    private function library(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->dbDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }


    /** An address has one stand-in in both files of an export, and the live Events rows keep it whole. */
    public function testBothFilesShowOneStandInForOneAddress(): void
    {
        $library = $this->library();
        $db = $library->getDb();
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->dbDir);
        self::assertTrue($runtime->ensureAttached($db)->isSuccess());
        $db->exec("INSERT INTO jobs (id, task_key, status, error_message) VALUES (1, 'x', 'failed', 'API token refused from 198.51.100.78: 403')");
        $db->exec("INSERT INTO runtime.events (created_at, last_at, level, kind, message, source_tag, pid, match_key) VALUES
            ('2026-11-25', '2026-11-25', 'warning', 'warning', 'API token refused from 198.51.100.77: 401', 'index', 1, 'a'),
            ('2026-11-25', '2026-11-25', 'warning', 'warning', 'API token refused from 198.51.100.78: 403', 'index', 1, 'b')");

        $result = $this->serviceFor($library)->createExport();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $export = $result->getValue();
        $bytes = [];
        foreach (['path', 'tasks_path'] as $key) {
            $bytes[$key] = (string) gzdecode((string) file_get_contents($export[$key]));
            self::assertStringNotContainsString('198.51.100', $bytes[$key]);
        }
        self::assertStringContainsString('API token refused from [address 1]: 403', $bytes['path']);
        self::assertStringContainsString('API token refused from [address 1]: 403', $bytes['tasks_path']);
        self::assertStringContainsString('API token refused from [address 2]: 401', $bytes['tasks_path']);
        self::assertSame(2, $db->querySingle("SELECT COUNT(*) FROM runtime.events WHERE message LIKE '%198.51.100.7%'"));
    }
}
