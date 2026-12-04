<?php

declare(strict_types=1);

namespace Tests\Integration\Kernel;

use App\Backup\PendingConfigRestore;
use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Database\DatabaseOpenedRecord;
use App\Core\Database\NewDatabaseConsent;
use App\Kernel\Bootstrap;
use DI\DependencyException;
use DI\NotFoundException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A start that an exception stopped partway is not taken as finished by the next one.
 *
 * The web asks for the start again on every request. A start stopped after the database
 * upgrade has read no stored setting, so the next request must run the start again and
 * meet the same reason, rather than serve pages on the settings' defaults.
 *
 * Mirrors: src/Kernel/Bootstrap.php.
 */
final class BootstrapInterruptedStartTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $configPath;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('interrupted-start');
        foreach (['log', 'db', 'trash', 'temp', 'data', 'media'] as $sub) {
            mkdir($root . '/' . $sub, 0777, true);
        }
        $template = (new ConfigDocumentLoader())->load(__DIR__ . '/../../../src/Config/.config.json.template');
        self::assertTrue($template->isSuccess(), $template->getMessage());
        $document = $template->getValue();
        /** @var array<string, mixed> $global */
        $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
        $global['log_dir'] = $root . '/log';
        $global['db_dir'] = $root . '/db';
        $global['trash_dir'] = $root . '/trash';
        $global['temp_dir'] = $root . '/temp';
        $global['transcode_dir'] = $root . '/temp';
        $document['global_config'] = $global;
        $document['libraries'] = [['id' => 'movies', 'name' => 'Movies', 'media_type' => 'movie', 'paths' => [['path' => $root . '/media']]]];
        $document['connections'] = [];
        $this->configPath = $root . '/config.json';
        file_put_contents($this->configPath, json_encode($document, JSON_PRETTY_PRINT));

        putenv('TABULARR_DB_PATH=' . $root . '/db/tabularr.db');
        putenv(AppDataRoot::ENV_VAR . '=' . $root . '/data');
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    public function testAStartStoppedAfterTheDatabaseUpgradeRunsAgainAndFinishesOnceItsCauseIsGone(): void
    {
        // A lost database stops the first start with its container kept, which is the one
        // place a test can reach a service of the start that follows.
        DatabaseOpenedRecord::in(AppDataRoot::runtimeDir())->record((string) getenv('TABULARR_DB_PATH'));
        $bootstrap = new Bootstrap();
        $bootstrap->initialize(['silent' => true], $this->configPath);
        self::assertNotNull($bootstrap->databaseUnavailable());
        self::assertTrue(NewDatabaseConsent::in(AppDataRoot::runtimeDir())->grant());

        $container = $bootstrap->getContainer();
        // A service of the start's last part that cannot be built stops the start there.
        $container->set(PendingConfigRestore::class, \DI\get('a.service.that.is.missing'));

        foreach (['the start', 'the request after it'] as $try) {
            $reason = 'none, so the start that did not finish was taken as finished';
            try {
                $bootstrap->initialize(['silent' => true], $this->configPath);
                // @phpstan-ignore catch.swallowedException (what is thrown is the observation under test)
            } catch (NotFoundException|DependencyException $stopped) {
                $reason = $stopped->getMessage();
            }
            self::assertStringContainsString('a.service.that.is.missing', $reason, $try);
        }

        $container->set(PendingConfigRestore::class, \DI\autowire());
        $bootstrap->initialize(['silent' => true], $this->configPath);
        self::assertNull($bootstrap->databaseUnavailable());
    }
}
