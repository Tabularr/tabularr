<?php

declare(strict_types=1);

namespace Tests\Integration\Backup\SupportExport;

use App\Backup\SupportExport\SupportExportSanitizer;
use App\Backup\SupportExport\SupportExportService;
use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\AddressRedactor;
use App\Core\Utils\ByteFormatter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies exported archive bytes and preserves diagnostic text in the source database. */
final class SupportExportLogSecretProbeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testRuntimeTextSecretsDoNotLeaveInEitherArchive(): void
    {
        $root = $this->createTemporaryDirectory('support-secret-probe');
        $previous = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $root);
        AppDataRoot::resetForTests();
        $library = null;
        try {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($root);
            $logger = self::createStub(LoggerInterface::class);
            $library = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $logger);
            $db = $library->getDb();
            $db->exec('CREATE TABLE diagnostic_library (id INTEGER, marker TEXT)');
            $db->exec("INSERT INTO diagnostic_library VALUES (1, 'library-marker')");
            $runtime = new RuntimeDatabase($logger, $root);
            $attached = $runtime->ensureAttached($db);
            self::assertTrue($attached->isSuccess(), $attached->getMessage());

            $secrets = ['wo68-probe-runtime-token', 'd283NTpydW50aW1l', 'wo75-api-key', 'wo75-plex-token',
                'wo75-query-key', 'wo75-query-token', 'wo75-url-password'];
            $text = "runtime-marker\nAuthorization: Bearer wo68-probe-runtime-token\n"
                . "Authorization: Basic d283NTpydW50aW1l\nX-Api-Key: wo75-api-key\nX-Plex-Token: wo75-plex-token\n"
                . "https://operator:wo75-url-password@host/api?apikey=wo75-query-key&token=wo75-query-token&page=2\n"
                . str_repeat("padding\n", 5000);
            $json = json_encode(['detail' => $text], JSON_THROW_ON_ERROR);
            $rows = [
                ['INSERT INTO runtime.job_logs (job_id, raw_output) VALUES (7, :text)', $text],
                ['INSERT INTO runtime.job_files (job_id, media_file_id, file_path, raw_output, report_json, data_json)
                  VALUES (7, 1, :text, :text, :json, :json)', $text],
                ['INSERT INTO runtime.job_data_groups (job_id, group_key, group_label, data_json)
                  VALUES (7, :text, :text, :json)', $text],
                ["INSERT INTO runtime.events (created_at, last_at, level, kind, message, origin, source_tag, pid, match_key)
                  VALUES ('2026-10-06 12:00:00', '2026-10-06 12:00:00', 'info', 'task', :text, :text, :text, 1, :text)", $text],
            ];
            foreach ($rows as [$sql, $value]) {
                $statement = $db->prepare($sql);
                self::assertNotFalse($statement);
                $statement->bindValue(':text', $value, SQLITE3_TEXT);
                if (str_contains($sql, ':json')) {
                    $statement->bindValue(':json', $json, SQLITE3_TEXT);
                }
                $inserted = $statement->execute();
                self::assertNotFalse($inserted);
                $inserted->finalize();
                $statement->close();
            }
            $db->exec('CREATE TABLE runtime.future_diagnostics (
                id INTEGER PRIMARY KEY, message TEXT, flexible_value BLOB, number INTEGER,
                fraction REAL, missing TEXT, bytes BLOB,
                generated TEXT GENERATED ALWAYS AS (message || \' generated\') STORED
            ) WITHOUT ROWID');
            $statement = $db->prepare('INSERT INTO runtime.future_diagnostics
                (id, message, flexible_value, number, fraction, missing, bytes)
                VALUES (1, :text, :text, 42, 1.5, NULL, :bytes)');
            self::assertNotFalse($statement);
            $statement->bindValue(':text', $text, SQLITE3_TEXT);
            $statement->bindValue(':bytes', "\x00diagnostic-bytes", SQLITE3_BLOB);
            $inserted = $statement->execute();
            self::assertNotFalse($inserted);
            $inserted->finalize();
            $statement->close();

            $service = new SupportExportService($library, new SupportExportSanitizer($logger, new AddressRedactor()), new ByteFormatter(), $logger);
            $result = $service->createExport();
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $export = $result->getValue();
            foreach (['path' => 'library-marker', 'tasks_path' => 'runtime-marker'] as $key => $marker) {
                $bytes = gzdecode((string) file_get_contents($export[$key]));
                self::assertIsString($bytes);
                self::assertStringContainsString($marker, $bytes);
                foreach ($secrets as $secret) {
                    self::assertFalse(str_contains($bytes, $secret), $key . ' contains ' . $secret . '.');
                }
                if ($key === 'tasks_path') {
                    self::assertStringContainsString('[redacted]', $bytes);
                    self::assertStringContainsString('operator:', $bytes);
                    self::assertStringContainsString('page=2', $bytes);
                    $copyPath = $root . '/inspect-runtime.db';
                    file_put_contents($copyPath, $bytes);
                    $copy = new SqliteConnection($copyPath, SQLITE3_OPEN_READONLY);
                    $exportedJson = $copy->querySingle('SELECT data_json FROM job_files');
                    self::assertIsString($exportedJson);
                    self::assertTrue(json_validate($exportedJson));
                    self::assertSame([42, 1.5, null, "\x00diagnostic-bytes"], array_values((array) $copy->querySingle(
                        'SELECT number, fraction, missing, bytes FROM future_diagnostics',
                        true,
                    )));
                    self::assertSame('text', $copy->querySingle('SELECT typeof(flexible_value) FROM future_diagnostics'));
                    $copy->close();
                }
            }
            self::assertSame($text, $db->querySingle('SELECT raw_output FROM runtime.job_logs'));
            self::assertSame($text, $db->querySingle('SELECT raw_output FROM runtime.job_files'));
            self::assertSame($json, $db->querySingle('SELECT data_json FROM runtime.job_data_groups'));
            self::assertSame($text, $db->querySingle('SELECT message FROM runtime.events'));
            self::assertSame($text, $db->querySingle('SELECT message FROM runtime.future_diagnostics'));
        } finally {
            $library?->getDb()->close();
            putenv($previous === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $previous);
            AppDataRoot::resetForTests();
        }
    }
}
