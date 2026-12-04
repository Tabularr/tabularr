<?php

declare(strict_types=1);

namespace Tests\Unit\Kernel;

use PHPUnit\Framework\TestCase;

/**
 * The Mercure key migration runs before the settings hydrator in
 * {@see \App\Kernel\Bootstrap::initialize()}. The ordering is load-bearing and invisible at
 * the call site, so this reads the method.
 *
 * The migration promotes a value into config.json, and `ConfigSettingsHydrator::hydrate()`
 * carries that write back into the live `Config`. `MercureSettings` is a per-process static
 * memo built once from `Config` and never rebuilt. A boot that hydrates first hands the next
 * resolver a Config with an empty publisher key, which then stays frozen for the life of the
 * process.
 */
final class BootstrapMigrationOrderTest extends TestCase
{
    private function bootstrapSource(): string
    {
        $path = dirname(__DIR__, 3) . '/src/Kernel/Bootstrap.php';
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** A config.json restored from an older backup is cleaned of server.app_root at the next boot. */
    public function testBootstrapRunsTheAppRootKeyMigration(): void
    {
        self::assertStringContainsString(
            '$this->resolve($container, AppRootKeyMigration::class)->run()',
            $this->bootstrapSource(),
            'Bootstrap no longer removes the retired server.app_root from config.json.',
        );
    }

    /** A config.json restored from an older backup is cleaned of the retired keys at the next boot. */
    public function testBootstrapRunsTheRetiredConfigKeysMigration(): void
    {
        self::assertStringContainsString(
            '$this->resolve($container, RetiredConfigKeysMigration::class)->run()',
            $this->bootstrapSource(),
            'Bootstrap no longer removes the retired keys from config.json.',
        );
    }

    /** A start settles the backup rows a stopped backup left, after the schema is current. */
    public function testBootstrapSettlesTheBackupsAStopLeftAfterTheMigrator(): void
    {
        $source = $this->bootstrapSource();

        $settle = strpos($source, '$this->resolve($container, StoppedBackups::class)->settle(checkFiles: false)');
        $migrated = strpos($source, '$migrator->isCurrent()');

        self::assertIsInt($settle, 'A start no longer settles the backup rows a stopped backup left.');
        self::assertIsInt($migrated);
        self::assertGreaterThan($migrated, $settle, 'The settle reads system_backups, so it runs after the migrator.');
    }

    public function testTheMercureKeyMigrationRunsBeforeTheSettingsHydrator(): void
    {
        $source = $this->bootstrapSource();

        $migration = strpos($source, 'MercureLegacyKeyMigration::class');
        $hydrator = strpos($source, 'ConfigSettingsHydrator::class');

        self::assertIsInt($migration, 'Bootstrap no longer runs the Mercure legacy-key migration.');
        self::assertIsInt($hydrator, 'Bootstrap no longer runs the settings hydrator.');
        self::assertLessThan(
            $hydrator,
            $migration,
            'MercureLegacyKeyMigration must run BEFORE ConfigSettingsHydrator::hydrate(): Config was '
            . 'built from config.json before the migration wrote to it, and the hydrator is what pulls '
            . 'the promoted jwt key back into the live Config. Hydrate first and Config keeps the EMPTY '
            . 'key for the rest of this boot — which MercureSettings, a per-process static memo built '
            . 'once and never rebuilt, then freezes. bin/run.php resolves CliTaskRunner (and with it '
            . 'MercureSettings) straight after cli_boot(), so that CLI process would publish nothing '
            . 'for its entire life, and its own later hydrate() could not undo it.',
        );
    }
}
