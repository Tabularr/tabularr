<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Config\SettingsRegistry;
use App\Core\Database\Migration\Steps\V82CleanSubtitlesTaskId;
use App\Core\Database\SqliteConnection;
use App\Core\Process\ProcessEnvironment;
use App\Core\Process\ProcessSwitch;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A database update that fails, and one that stops after its tries, reach the Events page, though
 * `bin/migrate.php` ends at its boot with exit code 1 and never gets to the rest of the script.
 *
 * The update runs as a server starts it, in a process of its own, on a database whose step to v82
 * a trigger refuses, and the test reads `runtime.events` as the Events page does.
 */
final class UpdateFailureReachesTheEventsPageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('update-failure-events');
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

        $db = new SqliteConnection($this->root . '/db/tabularr.db');
        MigrationV81Fixture::load($db);
        // V82 renames the old task id in `jobs`, and a trigger that refuses the change fails the step.
        self::assertTrue($db->exec("INSERT INTO jobs (task_id) VALUES ('" . V82CleanSubtitlesTaskId::OLD_ID . "')"));
        self::assertTrue($db->exec("CREATE TRIGGER refuse_job_update BEFORE UPDATE ON jobs BEGIN SELECT RAISE(ABORT, 'refused'); END"));
        $db->close();
    }

    public function testTheFailureAndTheStopEachLandAnErrorOnTheEventsPage(): void
    {
        [$exitCode, $output] = $this->migrate();
        self::assertSame(1, $exitCode, $output);
        $errors = $this->errorEvents();
        self::assertCount(1, array_filter($errors, static fn(string $message): bool => str_contains($message, 'Migration step to v82')), implode("\n", $errors) . $output);

        for ($try = 2; $try <= SettingsRegistry::MIGRATION_TRIES + 1; ++$try) {
            [$exitCode, $output] = $this->migrate();
            self::assertSame(1, $exitCode, $output);
        }
        $stopped = array_filter($this->errorEvents(), static fn(string $message): bool => str_contains($message, 'The database update stopped after ' . SettingsRegistry::MIGRATION_TRIES . ' tries'));
        self::assertCount(1, $stopped, implode("\n", $this->errorEvents()));
        self::assertSame(
            [],
            array_values(array_filter($this->errorEvents(), static fn(string $message): bool => !str_contains($message, 'Renaming the subcleaner task ID to clean-subtitles'))),
            'Every error row names the step, so none repeats the reason without it.',
        );
    }

    /** @return list<string> The messages of the error rows of the Events page. */
    private function errorEvents(): array
    {
        $path = $this->root . '/db/runtime.db';
        self::assertFileExists($path);
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        $rows = $db->query("SELECT message FROM events WHERE level = 'error' ORDER BY id");
        $messages = [];
        while ($rows !== false && is_array($row = $rows->fetchArray(SQLITE3_NUM))) {
            $messages[] = is_string($row[0]) ? $row[0] : '';
        }
        $db->close();

        return $messages;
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

    private static function checkout(): string
    {
        return dirname(__DIR__, 5);
    }
}
