<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\SqliteConnection;
use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A script a session runs by hand from a worktree, with `TABULARR_DATA_DIR` at a data root whose
 * marker names another checkout, is held as a preview is: `bin/migrate.php` and `bin/run.php`
 * exit 1 with the reason before anything opens the database, and write no backup and no
 * migration state into the root. The checkout the marker names is not held.
 */
final class SharedCopyCliTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('shared-copy-cli');
        mkdir($this->root . '/db');
        mkdir($this->root . '/log');
        $template = (string) file_get_contents(self::checkout() . '/src/Config/.config.json.template');
        $config = json_decode(str_starts_with($template, "\xEF\xBB\xBF") ? substr($template, 3) : $template, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertIsArray($config['global_config']);
        $config['global_config']['db_dir'] = $this->root . '/db';
        $config['global_config']['log_dir'] = $this->root . '/log';
        file_put_contents($this->root . '/config.json', json_encode($config, JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function scripts(): iterable
    {
        yield 'bin/migrate.php' => ['bin/migrate.php', []];
        yield 'bin/run.php' => ['bin/run.php', ['--list']];
    }

    /** @param list<string> $arguments */
    #[DataProvider('scripts')]
    public function testAWorktreesScriptIsHeldAtACopyNewerThanItsCode(string $script, array $arguments): void
    {
        $this->markRoot($this->createTemporaryDirectory('main-checkout'));
        $this->seed($this->root . '/db', SchemaMigrator::SCHEMA_VERSION + 1);
        $before = $this->fingerprints($this->root . '/db');

        [$exitCode, $output] = $this->runScript($script, $arguments, '');

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('which is newer than this worktree\'s code', $output . $this->appLog());
        $this->assertNothingChanged($before, $this->root . '/db');
    }

    /**
     * `bin/migrate.php` on another database at another schema would back it up into the shared
     * root and prune there, and it is held before it does.
     */
    public function testAWorktreesMigrationOfAnotherDatabaseIsHeld(): void
    {
        $this->markRoot($this->createTemporaryDirectory('main-checkout'));
        mkdir($this->root . '/other');
        $this->seed($this->root . '/other', SchemaMigrator::SCHEMA_VERSION - 1);
        $before = $this->fingerprints($this->root . '/other');

        [$exitCode, $output] = $this->runScript('bin/migrate.php', [], $this->root . '/other/tabularr.db');

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('TABULARR_DB_PATH names', $output . $this->appLog());
        $this->assertNothingChanged($before, $this->root . '/other');
    }

    /**
     * 726-REVIEW-STAGED-SECOND-ROUND 2: a script on a data root with no marker of its own whose
     * config.json names the shared copy's folder in `db_dir` is held by the marker in that folder.
     */
    /** @param list<string> $arguments */
    #[DataProvider('scripts')]
    public function testAScriptOnARootThatNamesTheSharedCopysFolderIsHeld(string $script, array $arguments): void
    {
        $this->seed($this->root . '/db', SchemaMigrator::SCHEMA_VERSION + 1);
        file_put_contents($this->root . '/db/shared-copy.json', (string) json_encode(['reference_checkout' => str_replace('\\', '/', $this->createTemporaryDirectory('main-checkout'))]));
        $before = $this->fingerprints($this->root . '/db');

        [$exitCode, $output] = $this->runScript($script, $arguments, '');

        self::assertFileDoesNotExist($this->root . '/shared-copy.json', 'The data root carries no marker of its own.');
        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('which is newer than this worktree\'s code', $output . $this->appLog());
        $this->assertNothingChanged($before, $this->root . '/db');
    }

    /** The checkout the marker names runs as it does on any root, and meets the newer copy's own refusal. */
    public function testTheCheckoutTheMarkerNamesIsNotHeld(): void
    {
        $this->markRoot(self::checkout());
        $this->seed($this->root . '/db', SchemaMigrator::SCHEMA_VERSION + 1);

        [$exitCode, $output] = $this->runScript('bin/run.php', ['--list'], '');

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('or install the newer version again', $output);
        self::assertStringNotContainsString('newer than this worktree', $output . $this->appLog());
    }

    /** @param array<string, string> $before */
    private function assertNothingChanged(array $before, string $folder): void
    {
        self::assertSame($before, $this->fingerprints($folder), 'The database and its runtime.db are untouched, and nothing was added beside them.');
        self::assertFileDoesNotExist($this->root . '/runtime/migration-state.json', 'No migration was announced.');
        self::assertSame([], $this->fingerprints($this->root . '/backups'), 'No backup was made, and retention removed none.');
    }

    /**
     * Runs the script with the data root and `TABULARR_DB_PATH`, and returns its exit code and output.
     *
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function runScript(string $script, array $arguments, string $databasePath): array
    {
        $environment = ProcessEnvironment::forChild(['TABULARR_DATA_DIR' => $this->root, 'TABULARR_DB_PATH' => $databasePath]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [PHP_BINARY, self::checkout() . '/' . $script, ...$arguments],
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

    /** The app.log the script wrote, or nothing. */
    private function appLog(): string
    {
        $log = '';
        foreach (glob($this->root . '/log/*.log') ?: [] as $file) {
            $log .= (string) file_get_contents($file);
        }

        return $log;
    }

    private function seed(string $folder, int $version): void
    {
        $database = new SqliteConnection($folder . '/tabularr.db');
        MigrationV81Fixture::load($database);
        self::assertTrue($database->exec('PRAGMA user_version = ' . $version));
        $database->close();
    }

    /**
     * Each file in the folder, by name, with a hash of its bytes.
     *
     * @return array<string, string>
     */
    private function fingerprints(string $folder): array
    {
        $hashes = [];
        foreach (scandir($folder) ?: [] as $name) {
            if (is_file($folder . '/' . $name)) {
                $hashes[$name] = (string) hash_file('sha256', $folder . '/' . $name);
            }
        }

        return $hashes;
    }

    private static function checkout(): string
    {
        return dirname(__DIR__, 5);
    }

    /**
     * Writes the marker the main checkout's data root carries, naming `$checkout`, in the form
     * `tools/preview-server.php` writes it.
     */
    private function markRoot(string $checkout): void
    {
        file_put_contents($this->root . '/shared-copy.json', (string) json_encode(['reference_checkout' => str_replace('\\', '/', $checkout)]));
    }
}
