<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Deployment\CaddyfileRenderer;
use App\Config\Deployment\CaddyfileSettingsFactory;
use App\Config\Deployment\FfiSupply;
use App\Config\SettingsRegistry;
use App\Core\Lifecycle\ContainerData;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnusedTempPath;

/**
 * config.json must drive the generated Caddyfile.
 *
 * Every `server.*` key read with `settingBool()` or `settingInt()` resolves through
 * `app_settings`. They are `store => file` keys, so all seven return their registry defaults and
 * the knobs do nothing, and worker mode cannot be turned off by editing the file the whole
 * mechanism is named after.
 *
 * {@see CaddyfileConvergenceTest} cannot catch that. It renders the real config.json, which
 * carries none of these keys, so what the document says and the registry default are the same
 * value, and a reader that ignored the document is indistinguishable from one that honored it.
 *
 * Every case below therefore uses values that differ from the registry default. A fixture that
 * agrees with the default proves nothing.
 */
final class CaddyfileSettingsFactoryTest extends TestCase
{
    /** @var list<string> Every document configWith() wrote, because it writes one per call. */
    private array $configPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->configPaths as $path) {
            UnusedTempPath::sweep($path);
        }
    }

    /**
 * @param array<string, mixed> $serverKeys
 */
    private function configWith(array $serverKeys): Config
    {
        $document = [
            'schema_version' => 2,
            'global_config' => [
                'data_dir' => sys_get_temp_dir(),
                'log_dir' => '',
                'mercure_publisher_jwt_key' => 'pub',
                'mercure_subscriber_jwt_key' => 'sub',
                ...$serverKeys,
            ],
            'path_mappings' => ['client_mounts' => []],
            'connections' => [],
            'libraries' => [],
        ];

        $path = UnusedTempPath::with('cfg-', '.json');
        $this->configPaths[] = $path;
        file_put_contents(
            $path,
            json_encode($document, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
        );

        return new Config([], $path);
    }

    public function testWorkerModeOffInConfigJsonReachesTheSettings(): void
    {
        self::assertTrue(
            SettingsRegistry::defaultBool('server.worker_mode'),
            'fixture assumption: the default is ON, so false is a real difference',
        );

        $settings = (new CaddyfileSettingsFactory())
            ->fromConfig($this->configWith(['server.worker_mode' => false]));

        self::assertFalse($settings->workerMode);
    }

    /**
 * The end-to-end shape of what the user actually does: set the key, re-render, and
 * expect the worker block to be gone.
 */
    public function testWorkerModeOffRemovesTheWorkerBlockFromTheRenderedFile(): void
    {
        $template = file_get_contents(__DIR__ . '/../../../../Caddyfile.template');
        self::assertNotFalse($template);

        $settings = (new CaddyfileSettingsFactory())->fromConfig($this->configWith([
            'server.worker_mode' => false,
        ]));

        $result = (new CaddyfileRenderer())->render($template, $settings, FfiSupply::none());
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringNotContainsString('worker {', $result->getValue());
    }

    /**
     * Changing the port is one edit. A config.json an earlier version wrote still names the hub
     * on 7676, and the render serves the hub on the new port with the pages, because the hub is
     * this same Caddy site.
     */
    public function testANewPortRendersBesideAnOldHubAddress(): void
    {
        $template = file_get_contents(__DIR__ . '/../../../../Caddyfile.template');
        self::assertNotFalse($template);

        $settings = (new CaddyfileSettingsFactory())->fromConfig($this->configWith([
            'mercure_hub_url' => 'http://127.0.0.1:7676/.well-known/mercure',
            'server.port' => 7777,
        ]));

        $result = (new CaddyfileRenderer())->render($template, $settings, FfiSupply::none());
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString(":7777 {\n", $result->getValue());
    }

    public function testEveryNumericKnobIsReadFromTheDocument(): void
    {
        // All deliberately different from their registry defaults (2/4/256/300/7676).
        $settings = (new CaddyfileSettingsFactory())->fromConfig($this->configWith([
            'server.worker_count' => 3,
            'server.php_threads' => 9,
            'server.memory_limit_mb' => 512,
            'server.max_execution_time' => 120,
            'server.port' => 7676,
        ]));

        self::assertSame(3, $settings->workerCount);
        self::assertSame(9, $settings->phpThreads);
        self::assertSame(512, $settings->memoryLimitMb);
        self::assertSame(120, $settings->maxExecutionTime);
    }

    /**
     * The app root is the folder this code runs from, whatever a copied config.json names.
     * A config.json carried over from a tree install once made a package serve that tree's
     * code against the package's data root.
     */
    public function testAConfiguredAppRootIsIgnoredForTheFolderTheCodeRunsFrom(): void
    {
        $settings = (new CaddyfileSettingsFactory())
            ->fromConfig($this->configWith(['server.app_root' => '/home/someone/scripts']));

        self::assertSame(str_replace('\\', '/', AppDataRoot::programRoot()), $settings->appRoot);
        self::assertFileExists($settings->appRoot . '/web/index.php', 'It must be the directory Caddy serves.');
    }

    public function testAnAbsentAppRootIsTheFolderTheCodeRunsFrom(): void
    {
        $settings = (new CaddyfileSettingsFactory())->fromConfig($this->configWith([]));

        self::assertSame(str_replace('\\', '/', AppDataRoot::programRoot()), $settings->appRoot);
        self::assertStringNotContainsString('\\', $settings->appRoot, 'Caddy takes forward slashes on every platform.');
    }

    /** No store declares the retired key, so nothing seeds it into a new config.json. */
    public function testTheRetiredKeyIsNeitherRegisteredNorSeeded(): void
    {
        self::assertNotContains('server.app_root', SettingsRegistry::fileBackedKeys());

        $template = file_get_contents(dirname(__DIR__, 4) . '/src/Config/.config.json.template');
        self::assertIsString($template);
        self::assertStringNotContainsString('server.app_root', $template);
    }

    /**
 * An absent key still falls back to the registry. The reason the broken version
 * looked fine for so long, and behavior worth keeping deliberately.
 */
    public function testAnAbsentKeyFallsBackToTheRegistryDefault(): void
    {
        $settings = (new CaddyfileSettingsFactory())->fromConfig($this->configWith([]));

        self::assertSame(SettingsRegistry::defaultBool('server.worker_mode'), $settings->workerMode);
        self::assertSame(SettingsRegistry::defaultInt('server.worker_count'), $settings->workerCount);
        self::assertSame(SettingsRegistry::defaultInt('server.php_threads'), $settings->phpThreads);
    }

    /**
 * JSON `false` and the string `"0"` must both mean off. config.json is hand-edited
 * during exactly this exercise, and a boolean that only understands one spelling is a
 * knob that appears to do nothing.
 */
    public function testBothJsonAndStringSpellingsOfFalseAreHonored(): void
    {
        foreach ([false, 'false', '0', 0] as $spelling) {
            $settings = (new CaddyfileSettingsFactory())
                ->fromConfig($this->configWith(['server.worker_mode' => $spelling]));

            self::assertFalse(
                $settings->workerMode,
                'spelling ' . var_export($spelling, true) . ' should mean worker mode off',
            );
        }
    }

    /** A container's log holds the server's warnings and errors, and every other shape's its notices as well. */
    public function testTheServerLogsLessInAContainer(): void
    {
        try {
            putenv(ContainerData::ENV);
            self::assertSame('INFO', (new CaddyfileSettingsFactory())->fromConfig($this->configWith([]))->logLevel);
            putenv(ContainerData::ENV . '=anonymous');
            self::assertSame('WARN', (new CaddyfileSettingsFactory())->fromConfig($this->configWith([]))->logLevel);
        } finally {
            putenv(ContainerData::ENV);
        }
    }

    /**
     * A container's server gives an open connection, such as a browser's live updates, one second at a
     * stop rather than five, because Docker Desktop ends a container about three seconds after it asks
     * it to stop, and the stop has to finish first.
     */
    public function testAContainersServerClosesOpenConnectionsWithinASecondAtAStop(): void
    {
        try {
            putenv(ContainerData::ENV);
            self::assertSame(SettingsRegistry::SERVER_SHUTDOWN_GRACE_SECONDS, (new CaddyfileSettingsFactory())->fromConfig($this->configWith([]))->shutdownGraceSeconds);
            putenv(ContainerData::ENV . '=kept');
            self::assertSame(1, (new CaddyfileSettingsFactory())->fromConfig($this->configWith([]))->shutdownGraceSeconds);
        } finally {
            putenv(ContainerData::ENV);
        }
    }

    /** The admin socket sits in the data root's runtime folder, and no config.json key moves it. */
    public function testTheAdminSocketIsInTheRuntimeFolder(): void
    {
        $settings = (new CaddyfileSettingsFactory())->fromConfig($this->configWith(['server.admin_port' => 2019]));

        self::assertSame(CaddyfileSettingsFactory::adminSocket(AppDataRoot::adminSocketPath()), $settings->adminSocket);
    }

    /** A path every platform takes is kept in forward slashes, and a longer one turns the endpoint off. */
    public function testASocketPathPastTheLimitTurnsTheEndpointOff(): void
    {
        $limit = CaddyfileSettingsFactory::MAX_ADMIN_SOCKET_BYTES;
        $fits = 'C:\\' . str_repeat('a', $limit - 3);
        $tooLong = $fits . 'b';

        self::assertSame('C:/' . str_repeat('a', $limit - 3), CaddyfileSettingsFactory::adminSocket($fits));
        self::assertNull(CaddyfileSettingsFactory::adminSocket($tooLong));
        self::assertSame(103, $limit, 'macOS holds 104 bytes including the terminator');
    }
}
