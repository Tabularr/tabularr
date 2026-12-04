<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Backup\Recovery\PreUpdateBackupName;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The installer checks the installed data before it installs an older build, and asks before it goes on over newer data. */
final class DowngradePreflightTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The oldest database schema the target in these tests brings up to date. */
    private const int MINIMUM_SCHEMA = 70;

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
        self::assertStringContainsString('Continue with the downgrade anyway?', $script, 'A check that could not run still asks.');
        self::assertStringContainsString("CompareText(ParamStr(I), '/FORCEDOWNGRADE')", $script);
        self::assertStringContainsString('if WizardSilent then', $script);
    }

    /**
     * On newer data the report names the backup the older version offers, which is the newest one
     * an update made from a schema it opens, and says what restoring it loses.
     */
    public function testNewerDataNamesTheBackupTheOlderVersionOffers(): void
    {
        $root = $this->newerInstall();
        mkdir($root . '/backups');
        $offered = PreUpdateBackupName::stem('v0.3.0.300-beta', 76, (int) strtotime('2026-12-04 10:15:00 UTC')) . '.db.gz';
        foreach ([
            $offered,
            PreUpdateBackupName::stem('v0.2.0.200-beta', 70, (int) strtotime('2026-11-01 08:00:00 UTC')) . '.db',
            // Made from a schema the target cannot open, so never offered.
            PreUpdateBackupName::stem('v0.4.0.400-beta', 77, (int) strtotime('2026-12-05 09:00:00 UTC')) . '.db',
        ] as $name) {
            file_put_contents($root . '/backups/' . $name, 'backup');
        }

        [$code, $report] = $this->report($root, 76, 3);

        self::assertSame(3, $code);
        self::assertStringContainsString('Tabularr offers to restore the backup made on 2026-12-04 10:15 UTC before the update to v0.3.0.300-beta changed the database.', $report);
        self::assertStringContainsString('Everything Tabularr recorded since then is lost, and your media files are not touched.', $report);
        // Setup's message box breaks a word wider than its text, and the file name of an update's
        // backup, about 63 characters with no space, always is, alone on its line or not. So the
        // report names the backup by its date, its update, and its folder, and the offer page
        // that opens after the install gives the file name.
        self::assertStringContainsString('That backup is in the folder ' . strtr($root, '\\', '/') . '/backups,', strtr($report, '\\', '/'));
        self::assertStringNotContainsString($offered, $report);
    }

    /**
     * A backup from a schema below the oldest one the target brings up to date is never offered,
     * as the app skips it, so the report names the newest one the target can restore.
     */
    public function testABackupFromBelowTheOldestSchemaTheTargetUpdatesIsSkipped(): void
    {
        $root = $this->newerInstall();
        mkdir($root . '/backups');
        foreach ([
            PreUpdateBackupName::stem('v0.2.0.200-beta', 72, (int) strtotime('2026-11-01 08:00:00 UTC')) . '.db',
            PreUpdateBackupName::stem('v0.3.0.300-beta', 71, (int) strtotime('2026-12-04 10:15:00 UTC')) . '.db',
        ] as $name) {
            file_put_contents($root . '/backups/' . $name, 'backup');
        }

        [$code, $report] = $this->report($root, 76, 3, 72);

        self::assertSame(3, $code);
        self::assertStringContainsString('the backup made on 2026-11-01 08:00 UTC before the update to v0.2.0.200-beta changed the database.', $report);
    }

    /**
     * A backup an update made still waits in the working folder beside the database while the
     * backup folder is on another disk, and the app offers it from there, so the report does too.
     */
    public function testABackupWaitingBesideTheDatabaseIsOffered(): void
    {
        $root = $this->newerInstall();
        mkdir($root . '/databases/.backup-working');
        file_put_contents(
            $root . '/databases/.backup-working/' . PreUpdateBackupName::stem('v0.3.0.300-beta', 76, (int) strtotime('2026-12-04 10:15:00 UTC')) . '.db.gz',
            'backup',
        );

        [$code, $report] = $this->report($root, 76, 3);
        [$configCode, $configReport] = $this->report($root, 77, 2);

        self::assertSame([3, 3], [$code, $configCode]);
        foreach ([$report, $configReport] as $answer) {
            self::assertStringContainsString('the backup made on 2026-12-04 10:15 UTC before the update to v0.3.0.300-beta changed the database.', $answer);
            // The copy waits beside the database, so the person who looks for it finds it there.
            $folder = $root . '/databases/.backup-working';
            self::assertStringContainsString('That backup is in the folder ' . (preg_match('#^[A-Za-z]:#', $folder) === 1 ? str_replace('/', '\\', $folder) : $folder) . ',', $answer);
        }
    }

    /** The check runs without the app's autoloader, so it reads backup names with a copy of the app's own pattern. */
    public function testTheCheckReadsBackupNamesWithThePatternOfTheApp(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/bin/check-downgrade.php');
        $pattern = (new \ReflectionClassConstant(PreUpdateBackupName::class, 'PATTERN'))->getValue();
        self::assertIsString($pattern);

        self::assertStringContainsString("preg_match('" . $pattern . "', basename(\$path), \$parts)", $script);
    }

    /** Setup shows the report's lines as lines, so the file name keeps the line of its own. */
    public function testSetupKeepsTheLinesOfTheReport(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/tabularr.iss');
        $start = strpos($script, 'function DowngradeCompatibilityError');
        self::assertNotFalse($start);
        $end = strpos($script, "
end;", $start);
        self::assertNotFalse($end);
        $check = substr($script, $start, $end - $start);

        self::assertStringNotContainsString("Detail := Detail + Trim(Lines[I]) + ' ';", $check, 'Joining the lines with spaces puts the file name back in the sentence.');
        self::assertStringContainsString('Detail := Detail + Trim(Lines[I]) + #13#10;', $check);
    }

    public function testNewerDataWithoutABackupSaysToInstallTheNewerVersion(): void
    {
        [$code, $report] = $this->report($this->newerInstall(), 76, 3);

        self::assertSame(3, $code);
        self::assertStringContainsString('No backup from before that update was found', $report);
        self::assertStringContainsString('install the newer version again instead', $report);
    }

    /** Setup asks over newer data, with No as the default, rather than refusing it. */
    public function testSetupAsksBeforeItInstallsOverNewerData(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/tabularr.iss');

        self::assertStringNotContainsString('Setup cannot safely downgrade this installation', $script);
        self::assertSame(1, preg_match('/if ResultCode = 3 then\s+begin\s+if WizardSilent then.*?MsgBox\(.*?Install \{#AppName\} \{#AppVersion\} anyway\?\', mbConfirmation, MB_YESNO or MB_DEFBUTTON2\)/s', $script));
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
        self::assertStringContainsString('MIN_SUPPORTED_VERSION', $build);
        self::assertStringContainsString('/DDbMinimumSchemaVersion=$databaseMinimumSchemaVersion', $build);
        $setup = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/tabularr.iss');
        self::assertStringContainsString("' -TargetMinimumDatabaseSchema {#DbMinimumSchemaVersion}'", $setup);
        $runner = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/check-downgrade.ps1');
        self::assertStringContainsString('$Checker $DataDir $TargetDatabaseSchema $TargetMinimumDatabaseSchema $TargetConfigSchema $TargetVersion', $runner);
        self::assertStringContainsString('/DConfigSchemaVersion=$configSchemaVersion', $build);
    }

    /** A data root whose database is at schema 77. */
    private function newerInstall(): string
    {
        $root = $this->createTemporaryDirectory('downgrade-offer');
        mkdir($root . '/databases');
        file_put_contents($root . '/config.json', json_encode(['schema_version' => 3, 'global_config' => ['db_dir' => '']], JSON_THROW_ON_ERROR));
        $database = new SqliteConnection($root . '/databases/tabularr.db');
        $database->exec('CREATE TABLE sample (id INTEGER PRIMARY KEY)');
        $database->exec('PRAGMA user_version = 77');
        $database->close();

        return $root;
    }

    /** @return array{int, string} The exit code and what the check printed. */
    private function report(string $root, int $databaseSchema, int $configSchema, int $minimumSchema = self::MINIMUM_SCHEMA): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/bin/check-downgrade.php', $root, (string) $databaseSchema, (string) $minimumSchema, (string) $configSchema, '0.2.0.1-beta'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }

    private function check(string $root, int $databaseSchema, int $configSchema): int
    {
        $script = dirname(__DIR__, 3) . '/bin/check-downgrade.php';
        $process = proc_open(
            [PHP_BINARY, $script, $root, (string) $databaseSchema, (string) self::MINIMUM_SCHEMA, (string) $configSchema, '0.1.0.1-beta'],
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
