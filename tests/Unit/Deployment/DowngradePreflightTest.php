<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The installer must refuse a build that cannot read the installed data. */
final class DowngradePreflightTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testNewerDatabaseSchemaBlocksDowngradeIncludingUncheckpointedWal(): void
    {
        $root = $this->createTemporaryDirectory('downgrade-preflight');
        mkdir($root . '/databases');
        file_put_contents($root . '/config.json', json_encode([
            'schema_version' => 3,
            'global_config' => ['db_dir' => ''],
        ], JSON_THROW_ON_ERROR));
        $database = new SqliteConnection($root . '/databases/tabularr.db');
        $database->exec('PRAGMA journal_mode = WAL');
        $database->exec('CREATE TABLE sample (id INTEGER PRIMARY KEY)');
        $database->exec('PRAGMA user_version = 77');

        try {
            self::assertSame(3, $this->check($root, 76, 3));
            self::assertSame(0, $this->check($root, 77, 3));
            self::assertSame(3, $this->check($root, 77, 2));
        } finally {
            $database->close();
        }
    }

    /** An editor's UTF-8 byte order mark must not make the check give up on the existing data. */
    public function testAConfigSavedWithAByteOrderMarkIsStillChecked(): void
    {
        $root = $this->createTemporaryDirectory('downgrade-bom');
        mkdir($root . '/databases');
        file_put_contents($root . '/config.json', "\xEF\xBB\xBF" . json_encode([
            'schema_version' => 3,
            'global_config' => ['db_dir' => ''],
        ], JSON_THROW_ON_ERROR));
        $database = new SqliteConnection($root . '/databases/tabularr.db');
        $database->exec('PRAGMA user_version = 77');

        try {
            self::assertSame(0, $this->check($root, 77, 3));
            self::assertSame(3, $this->check($root, 77, 2));
        } finally {
            $database->close();
        }
    }

    public function testConfiguredDatabaseDirectoryIsCheckedAndAMissingFileIsAnError(): void
    {
        $root = $this->createTemporaryDirectory('downgrade-configured-db');
        $databaseDirectory = $this->createTemporaryDirectory('downgrade-database-elsewhere');
        file_put_contents($root . '/config.json', json_encode([
            'schema_version' => '3',
            'global_config'  => ['db_dir' => $databaseDirectory],
        ], JSON_THROW_ON_ERROR));
        $database = new SqliteConnection($databaseDirectory . '/tabularr.db');
        $database->exec('PRAGMA user_version = 77');
        $database->close();

        self::assertSame(3, $this->check($root, 76, 3));
        unlink($databaseDirectory . '/tabularr.db');
        self::assertSame(2, $this->check($root, 76, 3));
    }

    public function testLegacyDataRootCustomFilenameAndPendingRestoreAreChecked(): void
    {
        $root = $this->createTemporaryDirectory('downgrade-legacy-root');
        $configuredRoot = $this->createTemporaryDirectory('downgrade-configured-root');
        mkdir($configuredRoot . '/databases');
        file_put_contents($root . '/config.json', json_encode([
            'schema_version' => 3,
            'global_config'  => ['data_dir' => $configuredRoot, 'db_dir' => ''],
            'defaults'       => ['defines' => ['tabularr.db-file=library-custom.db']],
        ], JSON_THROW_ON_ERROR));
        $livePath = $configuredRoot . '/databases/library-custom.db';
        $live = new SqliteConnection($livePath);
        $live->exec('PRAGMA user_version = 76');
        $live->close();
        $pending = new SqliteConnection($livePath . '.pending-restore');
        $pending->exec('PRAGMA user_version = 77');
        $pending->close();

        self::assertSame(3, $this->check($root, 76, 3));
    }

    public function testSetupChecksBeforeRemovingTheExistingSupervisor(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/tabularr.iss');
        self::assertStringContainsString('Result := DowngradeCompatibilityError();', $script);
        $prepareAt = strpos($script, 'function StopAndPrepare');
        self::assertNotFalse($prepareAt);
        $checkAt = strpos($script, 'Result := DowngradeCompatibilityError();', $prepareAt);
        $rememberAt = strpos($script, 'RememberRegisteredLogonTaskUser();', $prepareAt);
        self::assertNotFalse($checkAt);
        self::assertNotFalse($rememberAt);
        self::assertLessThan(
            $rememberAt,
            $checkAt,
        );
        self::assertStringContainsString('Flags: dontcopy noencryption', $script);
        self::assertStringContainsString('ResultCode = 3', $script);
        self::assertStringContainsString('Continue with the downgrade anyway?', $script);
        self::assertStringContainsString("CompareText(ParamStr(I), '/FORCEDOWNGRADE')", $script);
        self::assertStringContainsString('if WizardSilent then', $script);
    }

    public function testDowngradeReportUsesUtf8(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/check-downgrade.ps1');

        self::assertStringContainsString('-Encoding UTF8', $script);
        self::assertStringNotContainsString('-Encoding ascii', $script);
    }

    public function testInstallerBuildPassesTheCurrentSchemaVersionsToSetup(): void
    {
        $build = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/build-installer.ps1');

        self::assertStringContainsString('src\Core\Database\Migration\SchemaMigrator.php', $build);
        self::assertStringContainsString('src\Config\ConfigSchema.php', $build);
        self::assertStringContainsString('/DDbSchemaVersion=$databaseSchemaVersion', $build);
        self::assertStringContainsString('/DConfigSchemaVersion=$configSchemaVersion', $build);
    }

    private function check(string $root, int $databaseSchema, int $configSchema): int
    {
        $script = dirname(__DIR__, 3) . '/bin/check-downgrade.php';
        $process = proc_open(
            [PHP_BINARY, $script, $root, (string) $databaseSchema, (string) $configSchema, '0.1.0.1-beta'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        // PHP ends with 255 when it writes to a closed pipe, so its sentence is read first.
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process);
    }
}
