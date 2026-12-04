<?php

declare(strict_types=1);

namespace Tests\Support\Library;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\ScratchDataRoot;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Kernel\Bootstrap;
use PHPUnit\Framework\Assert;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Boots the whole app, as a worker does, on a data root of the test's own with no library and no
 * connection, so a test runs the services with the wiring production gives them. A restart boots it
 * again on the same root and database. The test's `tearDown()` calls {@see shutDownTheApp()}.
 */
trait BootsTheAppOnItsOwnRoot
{
    use CreatesTemporaryDirectories;

    private string $appRoot = '';
    private ?Bootstrap $app = null;

    /** Boots the app on a new root, named for the test, or again on the current one when the name is null. */
    private function bootTheApp(?string $name): void
    {
        if ($name !== null) {
            $this->appRoot = $this->createTemporaryDirectory('app-' . $name);
            foreach (['log', 'db', 'override', 'trash', 'temp', 'data'] as $sub) {
                mkdir($this->appRoot . '/' . $sub, 0777, true);
            }
            $template = (new ConfigDocumentLoader())->load(__DIR__ . '/../../../src/Config/.config.json.template');
            Assert::assertTrue($template->isSuccess(), $template->getMessage());
            $config = $template->getValue();
            $global = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
            $global['log_dir'] = $this->appRoot . '/log';
            $global['db_dir'] = $this->appRoot . '/db';
            $global['trash_dir'] = $this->appRoot . '/trash';
            $global['temp_dir'] = $this->appRoot . '/temp';
            $global['transcode_dir'] = $this->appRoot . '/temp';
            $config['global_config'] = $global;
            $config['libraries'] = [];
            $config['connections'] = [];
            file_put_contents($this->appRoot . '/config.json', json_encode(ScratchDataRoot::config($config), JSON_PRETTY_PRINT));
            putenv('TABULARR_DB_PATH=' . $this->appRoot . '/override/library.db');
            putenv(AppDataRoot::ENV_VAR . '=' . $this->appRoot . '/data');
        }
        $this->app = null;
        gc_collect_cycles();
        AppDataRoot::resetForTests();
        $this->app = new Bootstrap();
        $this->app->initialize([], $this->appRoot . '/config.json');
    }

    private function shutDownTheApp(): void
    {
        $this->app = null;
        gc_collect_cycles();
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function service(string $class): object
    {
        Assert::assertNotNull($this->app, 'The app is not booted.');
        $service = $this->app->getContainer()->get($class);
        Assert::assertInstanceOf($class, $service);

        return $service;
    }

    private function appDb(): SqliteConnection
    {
        return $this->service(MainDatabase::class)->getDb();
    }
}
