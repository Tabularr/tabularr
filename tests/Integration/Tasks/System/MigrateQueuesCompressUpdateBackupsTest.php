<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\System;

use App\Backup\Recovery\PreUpdateBackupName;
use App\Config\SettingsRegistry;
use App\Core\Database\SqliteConnection;
use App\Core\Process\ProcessEnvironment;
use App\Core\Process\ProcessSwitch;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\GzipFile;
use App\Tasks\System\CompressUpdateBackupsSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `bin/migrate.php` compresses no backup itself. It queues Compress Update Backups once, with the
 * trigger source auto, when a backup from before an update waits in the backup folder and
 * `backups.compress` is on, and it queues nothing while the setting is off or no backup waits.
 * The script runs as a server starts it after an update, with the Background runner switched off,
 * so nothing drains the queue and the queued run is what the script left.
 */
final class MigrateQueuesCompressUpdateBackupsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('migrate-queues-compression');
        foreach (['db', 'log', 'backups'] as $folder) {
            mkdir($this->root . '/' . $folder);
        }
        $template = (string) file_get_contents(self::checkout() . '/src/Config/.config.json.template');
        $config = json_decode(str_starts_with($template, "\xEF\xBB\xBF") ? substr($template, 3) : $template, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertIsArray($config['global_config']);
        $config['global_config']['db_dir'] = $this->root . '/db';
        $config['global_config']['log_dir'] = $this->root . '/log';
        $config['global_config']['db_backup_dir'] = $this->root . '/backups';
        file_put_contents($this->root . '/config.json', json_encode($config, JSON_THROW_ON_ERROR));

        // The first run builds the database, as a new installation's start does.
        [$exitCode, $output] = $this->migrate();
        self::assertSame(0, $exitCode, $output);
        self::assertFileExists($this->root . '/db/tabularr.db');
    }

    public function testMigrateQueuesTheTaskOnceAndCompressesNothingItself(): void
    {
        $copy = $this->waitingCopy('20261214_185704');

        [$exitCode, $output] = $this->migrate();

        self::assertSame(0, $exitCode, $output . $this->appLog());
        self::assertFileExists($copy, 'The backup stays as the update left it.');
        self::assertFileDoesNotExist($copy . GzipFile::SUFFIX, 'migrate.php compressed the backup itself.');
        self::assertSame([['queued', 'auto']], $this->compressionRuns(), 'One queued run of Compress Update Backups.');
    }

    /**
     * The run waits the startup delay, so a person who comes back from the update page meets a
     * calm Tabularr, and the wait is on the run's row, so a restart keeps it.
     */
    public function testTheQueuedRunWaitsTheStartupDelay(): void
    {
        $this->waitingCopy('20261214_185704');

        $before = time();
        [$exitCode, $output] = $this->migrate();
        $after = time();

        self::assertSame(0, $exitCode, $output);
        $db = new SqliteConnection($this->root . '/db/tabularr.db');
        $notBefore = Cast::toString($db->querySingle(sprintf("SELECT not_before FROM jobs WHERE task_key = '%s'", TaskKeys::of(CompressUpdateBackupsSystemTask::class))));
        $db->close();
        $startsAt = DbClock::parse($notBefore);
        self::assertNotNull($startsAt, 'The queued run starts at once: ' . $notBefore);
        self::assertGreaterThanOrEqual($before + SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $startsAt);
        self::assertLessThanOrEqual($after + SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $startsAt);
    }

    public function testASecondRunWhileTheFirstStillWaitsQueuesNoSecondRun(): void
    {
        $this->waitingCopy('20261214_185704');
        $this->migrate();

        [$exitCode, $output] = $this->migrate();

        self::assertSame(0, $exitCode, $output);
        self::assertCount(1, $this->compressionRuns(), 'The run already queued compresses every waiting copy.');
    }

    public function testMigrateQueuesNothingWhileBackupsAreKeptUncompressed(): void
    {
        $copy = $this->waitingCopy('20261214_185704');
        $this->setting('backups.compress', '0');

        [$exitCode, $output] = $this->migrate();

        self::assertSame(0, $exitCode, $output);
        self::assertSame([], $this->compressionRuns(), 'A run was queued while Compress Backups is off.');
        self::assertFileExists($copy);
        self::assertFileDoesNotExist($copy . GzipFile::SUFFIX);
    }

    public function testMigrateQueuesNothingWhenNoBackupWaits(): void
    {
        $compressed = $this->root . '/backups/' . PreUpdateBackupName::stem('v0.2.0.1-beta', 326, 1_765_738_624) . '.db' . GzipFile::SUFFIX;
        file_put_contents($compressed, 'an archive');

        [$exitCode, $output] = $this->migrate();

        self::assertSame(0, $exitCode, $output);
        self::assertSame([], $this->compressionRuns(), 'A run was queued with nothing to compress.');
    }

    /** A plain backup in the backup folder under the name an update gives it, made at `$stamp`. */
    private function waitingCopy(string $stamp): string
    {
        $path = $this->root . '/backups/' . PreUpdateBackupName::PREFIX . 'v0.2.0.1-beta_from_v326_' . $stamp . '.db';
        self::assertTrue(copy($this->root . '/db/tabularr.db', $path));
        self::assertNotNull(PreUpdateBackupName::parse(basename($path)));

        return $path;
    }

    private function setting(string $key, string $value): void
    {
        $db = new SqliteConnection($this->root . '/db/tabularr.db');
        $insert = $db->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (:key, :value)');
        self::assertNotFalse($insert);
        $insert->bindValue(':key', $key);
        $insert->bindValue(':value', $value);
        self::assertNotFalse($insert->execute());
        $db->close();
    }

    /**
     * The status and trigger source of every run of Compress Update Backups.
     *
     * @return list<array{string, string}>
     */
    private function compressionRuns(): array
    {
        $db = new SqliteConnection($this->root . '/db/tabularr.db');
        $select = $db->prepare('SELECT status, trigger_source FROM jobs WHERE task_key = :key ORDER BY id');
        self::assertNotFalse($select);
        $select->bindValue(':key', TaskKeys::of(CompressUpdateBackupsSystemTask::class));
        $rows = $select->execute();
        self::assertNotFalse($rows);
        $runs = [];
        while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $runs[] = [Cast::toString($row[0]), Cast::toString($row[1])];
        }
        $db->close();

        return $runs;
    }

    /**
     * Runs `bin/migrate.php` on the data root with the Background runner switched off, and returns
     * its exit code and output.
     *
     * @return array{int, string}
     */
    private function migrate(): array
    {
        $environment = ProcessEnvironment::forChild([
            'TABULARR_DATA_DIR' => $this->root,
            ProcessSwitch::BackgroundRunner->value => '1',
            ProcessSwitch::OutboundRequests->value => '1',
        ]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [PHP_BINARY, self::checkout() . '/bin/migrate.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }

    /** The logs the script wrote, or nothing. */
    private function appLog(): string
    {
        $log = '';
        foreach (glob($this->root . '/log/*.log') ?: [] as $file) {
            $log .= (string) file_get_contents($file);
        }

        return $log;
    }

    private static function checkout(): string
    {
        return dirname(__DIR__, 4);
    }
}
