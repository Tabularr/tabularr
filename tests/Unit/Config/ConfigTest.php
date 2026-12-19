<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\ConfigSchema;
use App\Config\SettingsRegistry;
use App\Core\Utils\NameMark;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ConfigTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot;
    private string $configPath;
    /** @var array<int, string> */
    private array $originalArgv = [];

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory('config');
        mkdir($this->tempRoot . '/logs', 0777, true);
        mkdir($this->tempRoot . '/db', 0777, true);
        mkdir($this->tempRoot . '/trash', 0777, true);
        mkdir($this->tempRoot . '/temp', 0777, true);
        mkdir($this->tempRoot . '/videos', 0777, true);
        mkdir($this->tempRoot . '/series', 0777, true);
        mkdir($this->tempRoot . '/music', 0777, true);

        // Pin the data root at the fixture: unset directory keys resolve under it,
        // and nothing escapes to the real <app>/data during the suite.
        putenv(AppDataRoot::ENV_VAR . '=' . $this->tempRoot);
        AppDataRoot::resetForTests();

        $this->configPath = $this->tempRoot . '/config.json';
        file_put_contents($this->configPath, json_encode([
            'schema_version' => 2,
            'global_config'  => [
                'log_dir'                       => $this->tempRoot . '/logs',
                'db_dir'                        => $this->tempRoot . '/db',
                'trash_dir'                     => $this->tempRoot . '/trash',
                'temp_dir'                      => $this->tempRoot . '/temp',
                'tdarr_base_url'                => 'http://legacy-tdarr.local:1234',
                'tdarr_cache_ttl'               => 60,
            ],
            'connections'    => [
                'sonarr_main' => [
                    'type'     => 'sonarr',
                    'enabled'  => true,
                    'address'  => 'localhost',
                    'port'     => 8989,
                    'ssl'      => false,
                    'base_url' => '',
                    'api_key'  => '',
                ],
                'radarr_main' => [
                    'type'     => 'radarr',
                    'enabled'  => true,
                    'address'  => 'localhost',
                    'port'     => 7878,
                    'ssl'      => false,
                    'base_url' => '',
                    'api_key'  => '',
                ],
                'tdarr_main'  => [
                    'type'     => 'tdarr',
                    'enabled'  => true,
                    'address'  => 'localhost',
                    'port'     => 8265,
                    'ssl'      => false,
                    'base_url' => '',
                    'api_key'  => '',
                ],
            ],
            'libraries'      => [
                [
                    'id'    => 'videos',
                    'name'  => 'Videos',
                    'paths' => [
                        [
                            'path'          => $this->tempRoot . '/videos',
                            'media_type'    => 'movie',
                            'connection_id' => 'radarr_main',
                        ],
                    ],
                ],
                [
                    'id'    => 'series',
                    'name'  => 'Series',
                    'paths' => [
                        [
                            'path'          => $this->tempRoot . '/series',
                            'media_type'    => 'series',
                            'connection_id' => 'sonarr_main',
                        ],
                    ],
                ],
                [
                    'id'    => 'music',
                    'name'  => 'Music',
                    'paths' => [
                        [
                            'path'          => $this->tempRoot . '/music',
                            'media_type'    => 'music',
                            'connection_id' => null,
                        ],
                    ],
                ],
            ],
            'defaults'       => [
                'directories'       => null,
                'files'             => null,
                'include_paths'     => null,
                'exclude_paths'     => null,
                'include_filenames' => null,
                'exclude_filenames' => null,
                'include_extensions' => null,
                'exclude_extensions' => null,
                'defines'           => [],
                'filters'           => [],
                'log_reasoning'     => false,
                'dry_run'           => false,
                'ignore_errors'     => false,
                'silent'            => false,
                'remux'             => false,
                'debug'             => false,
                'errors_only'       => false,
                'skip_hidden'       => true,
                'skip_processed'    => true,
                'remove_temp_tracks' => true,
                'deep_scan'         => true,
                'use_database'      => true,
                'show_progress'     => true,
                'check_file_use'    => true,
                'update_version_tag' => true,
                'write_log_file'    => true,
                'formatting'        => true,
                'delay_seconds'     => 0,
                'ignore'            => 0,
                'modified'          => 0,
                'auto_trim'         => 0,
                'diff'              => 0.025,
                'mediainfo_workers' => 1,
            ],
        ], JSON_THROW_ON_ERROR));

        /** @var array<int, string> $argv */
        $argv = $GLOBALS['argv'] ?? [];
        $this->originalArgv = $argv;
        $GLOBALS['argv'] = ['bin/mediainfo-sync'];
    }

    protected function tearDown(): void
    {
        $GLOBALS['argv'] = $this->originalArgv;
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    public function testMediaInfoWorkersGetterClampsNonPositiveScriptDefaultToOne(): void
    {
        $config = new Config([], $this->configPath);

        $config->runOptions()->setScriptDefaults(['mediainfo_workers' => 0]);

        $this->assertSame(1, $config->getMediaInfoWorkers());
    }

    public function testANewerConfigSchemaIsRejectedWithoutChangingTheFile(): void
    {
        $document = json_decode((string) file_get_contents($this->configPath), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $document['schema_version'] = ConfigSchema::VERSION + 1;
        $futureConfig = json_encode($document, JSON_THROW_ON_ERROR);
        file_put_contents($this->configPath, $futureConfig);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Install the Tabularr version that wrote it or a newer one');

        try {
            new Config([], $this->configPath);
        } finally {
            self::assertSame($futureConfig, file_get_contents($this->configPath));
        }
    }

    public function testANewerConfigSchemaWrittenAsDigitsIsRejected(): void
    {
        $document = json_decode((string) file_get_contents($this->configPath), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $document['schema_version'] = (string) (ConfigSchema::VERSION + 1);
        file_put_contents($this->configPath, json_encode($document, JSON_THROW_ON_ERROR));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('uses schema v' . (ConfigSchema::VERSION + 1));

        new Config([], $this->configPath);
    }

    public function testCliBootPrintsTheConfigSchemaRefusalWithoutAStackTrace(): void
    {
        $document = json_decode((string) file_get_contents($this->configPath), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $document['schema_version'] = ConfigSchema::VERSION + 1;
        file_put_contents($this->configPath, json_encode($document, JSON_THROW_ON_ERROR));

        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/bin/run.php', '--list'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(1, proc_close($process));
        self::assertStringContainsString('Install the Tabularr version that wrote it or a newer one', (string) $stderr);
        self::assertStringNotContainsString('Stack trace:', (string) $stdout . (string) $stderr);
    }

    public function testCliOverrideSetsMediaInfoWorkersGetter(): void
    {
        $config = new Config(['mediainfo-workers' => 6], $this->configPath);

        $this->assertSame(6, $config->getMediaInfoWorkers());
    }

    public function testScriptDefaultsCanSetMediaInfoWorkers(): void
    {
        $config = new Config([], $this->configPath);

        $config->runOptions()->setScriptDefaults(['mediainfo_workers' => 4]);

        $this->assertSame(4, $config->getMediaInfoWorkers());
    }

    public function testUpdateVersionTagCanBeDisabledFromScriptDefaults(): void
    {
        // This is the plumbing a run's own option rides through: per-job options
        // merged into the batch context reach Config via setScriptDefaults().
        $config = new Config([], $this->configPath);

        $config->runOptions()->setScriptDefaults(['update_version_tag' => false]);
        $this->assertFalse($config->runOptions()->isUpdateVersionTag());
    }

    public function testUpdateVersionTagCanBeEnabledFromScriptDefaults(): void
    {
        $config = new Config([], $this->configPath);

        $config->runOptions()->setScriptDefaults(['update_version_tag' => true]);
        $this->assertTrue($config->runOptions()->isUpdateVersionTag());
    }

    public function testFileSourceCanBeSetFromScriptDefaults(): void
    {
        $config = new Config([], $this->configPath);

        $config->runOptions()->setScriptDefaults(['file_source' => 'database']);

        $this->assertSame('database', $config->runOptions()->getFileSource());
    }

    public function testFileSourceCliOverrideWinsOverScriptDefaults(): void
    {
        $config = new Config(['file-source' => 'disk'], $this->configPath);

        $config->runOptions()->setScriptDefaults(['file_source' => 'database']);

        $this->assertSame('disk', $config->runOptions()->getFileSource());
    }

    /** `task_log_level` absent from global_config to the registered 'info' default. */
    public function testTaskLogLevelDefaultsToInfoWhenAbsent(): void
    {
        $config = new Config([], $this->configPath);

        $this->assertSame('info', $config->getTaskLogLevel());
    }

    /** A configured `task_log_level` is read, trimmed, and lowercased. Same normalization as minimum_log_level. */
    public function testTaskLogLevelIsReadAndNormalizedFromGlobalConfig(): void
    {
        $document = json_decode((string) file_get_contents($this->configPath), true);
        $this->assertIsArray($document);
        $globalConfig = $document['global_config'] ?? null;
        $this->assertIsArray($globalConfig);
        $globalConfig['task_log_level'] = '  DEBUG ';
        $document['global_config'] = $globalConfig;
        file_put_contents($this->configPath, json_encode($document, JSON_THROW_ON_ERROR));

        $config = new Config([], $this->configPath);

        $this->assertSame('debug', $config->getTaskLogLevel());
    }

    /**
 * The library page-cache size is the app's largest single memory decision. One
 * ceiling per process that opens the library. So it is a deployment knob rather
 * than a constant. Absent from config.json it must resolve to the registry default,
 * not to zero (which would silently drop the connection to SQLite's 8 MB default and
 * put every folder query back on disk).
 *
 * That default is now "Automatic", so absence means "size it for this library".
 * Which is what makes an upgrading config.json, written before the option existed,
 * pick the behavior up rather than staying pinned to a number nobody chose.
 */
    public function testLibraryCacheSizeIsAutomaticWhenUnconfigured(): void
    {
        $config = new Config([], $this->configPath);

        self::assertSame($config->automaticSettings()->libraryCacheSizeMb()->asInt(), $config->getLibraryCacheSizeMb());
    }

    /**
 * Automatic resolves to the measured ceiling on every install. The figure does not
 * track the library, so there is no fresh-install case that answers differently.
 */
    public function testAutomaticLibraryCacheSizeIsTheMeasuredCeiling(): void
    {
        $config = new Config([], $this->configPath);

        self::assertSame(
            SettingsRegistry::LIBRARY_CACHE_AUTO_MB,
            $config->getLibraryCacheSizeMb(),
        );
    }

    public function testLibraryCacheSizeIsReadFromGlobalConfigWhenSet(): void
    {
        $document = json_decode((string) file_get_contents($this->configPath), true);
        $this->assertIsArray($document);
        $globalConfig = $document['global_config'] ?? null;
        $this->assertIsArray($globalConfig);
        $globalConfig['library_cache_size_mb'] = 96;
        $document['global_config'] = $globalConfig;
        file_put_contents($this->configPath, json_encode($document, JSON_THROW_ON_ERROR));

        $config = new Config([], $this->configPath);

        self::assertSame(96, $config->getLibraryCacheSizeMb());
    }

    /** Absent from config.json, scan lanes are Automatic and say so in their reason. */
    public function testScanLanesAtOnceIsAutomaticWhenUnconfigured(): void
    {
        [$count, $reason] = (new Config([], $this->configPath))->scanLanesAtOnce();

        self::assertGreaterThanOrEqual(SettingsRegistry::SCAN_LANES_AUTO_MIN, $count);
        self::assertLessThanOrEqual(SettingsRegistry::SCAN_LANES_AUTO_MAX, $count);
        self::assertStringStartsWith('Automatic: ', $reason);
    }

    /** Automatic plans the provider lanes and the scan's size it is told about before it counts the others. */
    public function testScanLanesAtOnceCountsTheProviderLanesItIsGiven(): void
    {
        $config = new Config([], $this->configPath);
        [, $reason] = $config->scanLanesAtOnce(2, 100000);
        $expected = $config->automaticSettings()->scanLanes(2, 100000)->derivation;

        // The memory available moves between the two readings, so only its figure may differ.
        self::assertStringStartsWith('Automatic: ', $reason);
        self::assertTrue(
            str_contains($reason, 'for a scan of 100,000 files and 768 MB for the 2 metadata provider lanes') || str_contains($reason, 'memory is unknown'),
            $reason,
        );
        self::assertSame(
            preg_replace('/^[\d,]+ MB available/', 'N MB available', $expected),
            preg_replace('/^[\d,]+ MB available/', 'N MB available', substr($reason, strlen('Automatic: '))),
        );
    }

    /** A number set by hand wins, and a hand edit past the bounds is held to them. */
    public function testScanLanesAtOnceHonorsANumberAndHoldsItToTheBounds(): void
    {
        foreach (['3' => 3, '0' => 1, '99' => 16] as $stored => $expected) {
            $document = json_decode((string) file_get_contents($this->configPath), true);
            $this->assertIsArray($document);
            $globalConfig = $document['global_config'] ?? [];
            $this->assertIsArray($globalConfig);
            $globalConfig['scan.parallel_enrichment_processes'] = (string) $stored;
            $document['global_config'] = $globalConfig;
            file_put_contents($this->configPath, json_encode($document, JSON_THROW_ON_ERROR));

            self::assertSame(
                [$expected, NameMark::fromStars('set on the *Scanning* settings page')],
                (new Config([], $this->configPath))->scanLanesAtOnce(),
                'stored ' . $stored,
            );
        }
    }

    /** Absent from config.json, the parallel task cap is Automatic, inside its bounds. */
    public function testMaxParallelTasksIsAutomaticWhenUnconfigured(): void
    {
        $count = (new Config([], $this->configPath))->maxParallelTasks();

        self::assertGreaterThanOrEqual(SettingsRegistry::TASK_WORKERS_AUTO_MEMORY_MIN, $count);
        self::assertLessThanOrEqual(SettingsRegistry::TASK_WORKERS_AUTO_MAX, $count);
    }

    /** A number set by hand wins over Automatic, and a hand edit past the bounds is held to them. */
    public function testMaxParallelTasksHonorsANumberAndHoldsItToTheBounds(): void
    {
        foreach (['7' => 7, '0' => 1, '999' => 64] as $stored => $expected) {
            $document = json_decode((string) file_get_contents($this->configPath), true);
            $this->assertIsArray($document);
            $globalConfig = $document['global_config'] ?? [];
            $this->assertIsArray($globalConfig);
            $globalConfig['tasks.max_parallel_workers'] = (string) $stored;
            $document['global_config'] = $globalConfig;
            file_put_contents($this->configPath, json_encode($document, JSON_THROW_ON_ERROR));

            self::assertSame($expected, (new Config([], $this->configPath))->maxParallelTasks(), 'stored ' . $stored);
        }
    }

    public function testMainLogFileResolvesUnderTheDataRootWhenLogDirEmpty(): void
    {
        // log_dir intentionally absent. getMainLogFile() must apply the same
        // {root}/logs fallback as getLogDir(), not resolve to filesystem root
        // ("/<filename>").
        file_put_contents($this->configPath, json_encode([
            'schema_version' => 2,
            'global_config'  => [
                'minimum_log_level' => 'info',
            ],
            'connections'    => [
                'radarr_main' => [
                    'type'     => 'radarr',
                    'enabled'  => true,
                    'address'  => 'localhost',
                    'port'     => 7878,
                    'ssl'      => false,
                    'base_url' => '',
                    'api_key'  => '',
                ],
            ],
            'libraries'      => [
                [
                    'id'    => 'videos',
                    'name'  => 'Videos',
                    'paths' => [
                        ['path' => $this->tempRoot . '/videos', 'media_type' => 'movie', 'connection_id' => 'radarr_main'],
                    ],
                ],
            ],
            'defaults'       => ['mediainfo_workers' => 1],
        ], JSON_THROW_ON_ERROR));

        $config = new Config([], $this->configPath);

        $this->assertSame($this->tempRoot . '/logs', $config->getLogDir());
        $this->assertStringStartsWith($this->tempRoot . '/logs/', $config->getMainLogFile());
    }

    public function testDbBackupDirReturnsExplicitValueWhenSet(): void
    {
        // An explicit db_backup_dir wins over the data_dir/backups fallback,
        // mirroring how getDbDir()/getTrashDir() treat an explicit value.
        file_put_contents($this->configPath, json_encode([
            'schema_version' => 2,
            'global_config'  => [
                'data_dir'     => $this->tempRoot,
                'db_backup_dir' => $this->tempRoot . '/custom-backups',
            ],
            'connections'    => [
                'radarr_main' => [
                    'type' => 'radarr', 'enabled' => true, 'address' => 'localhost',
                    'port' => 7878, 'ssl' => false, 'base_url' => '', 'api_key' => '',
                ],
            ],
            'libraries'      => [],
            'defaults'       => ['mediainfo_workers' => 1],
        ], JSON_THROW_ON_ERROR));

        $config = new Config([], $this->configPath);

        $this->assertSame($this->tempRoot . '/custom-backups', $config->getDbBackupDir());
    }

    public function testDbBackupDirFallsBackToTheDataRootWhenUnset(): void
    {
        // No db_backup_dir -> {data root}/backups.
        file_put_contents($this->configPath, json_encode([
            'schema_version' => 2,
            'global_config'  => [],
            'connections'    => [
                'radarr_main' => [
                    'type' => 'radarr', 'enabled' => true, 'address' => 'localhost',
                    'port' => 7878, 'ssl' => false, 'base_url' => '', 'api_key' => '',
                ],
            ],
            'libraries'      => [],
            'defaults'       => ['mediainfo_workers' => 1],
        ], JSON_THROW_ON_ERROR));

        $config = new Config([], $this->configPath);

        $this->assertSame($this->tempRoot . '/backups', $config->getDbBackupDir());
    }

    public function testDbBackupDirNeverFallsOutOfTheDataRoot(): void
    {
        // There is no "nothing configured" case any more: the root always
        // resolves, so backups always have a home and BackupService's historical
        // <approot>/archive/backups fallback is unreachable.
        file_put_contents($this->configPath, json_encode([
            'schema_version' => 2,
            'global_config'  => [],
            'connections'    => [
                'radarr_main' => [
                    'type' => 'radarr', 'enabled' => true, 'address' => 'localhost',
                    'port' => 7878, 'ssl' => false, 'base_url' => '', 'api_key' => '',
                ],
            ],
            'libraries'      => [],
            'defaults'       => ['mediainfo_workers' => 1],
        ], JSON_THROW_ON_ERROR));

        $config = new Config([], $this->configPath);

        $this->assertSame($this->tempRoot . '/backups', $config->getDbBackupDir());
    }
}
