<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Config;
use App\Core\Process\ExternalTool;
use App\Core\Process\ManagedToolLocations;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\ToolPathSettings;
use Tests\Support\Temp\TemporaryDirectory;

/**
 * Builds a {@see ToolPathResolver} for tests, over a real {@see Config}.
 *
 * The Config is real rather than a mock. `createMock(Config::class)` would answer `''` from
 * `fileSettingString()` and so look like {@see self::offPath()}, but it would answer `''` just
 * as happily for a key that is misspelled, unregistered, or read through the wrong accessor.
 * Reading an actual config.json means these fixtures exercise the same registry lookup and the
 * same `store => file` refusal as production, so pointing one of these at a db-backed key
 * throws here, where it is cheap to notice.
 *
 * The resolver also resolves through a real {@see \App\Core\Process\ToolAvailability}, built by
 * {@see ToolAvailabilityFactory}, because the program a command names and the file the
 * pre-flight found are the same answer in production and must be here too. The fixtures below
 * install nothing and expose no well-known directories, so a test that says nothing about
 * managed tools gets the bare name off `PATH`.
 */
final class ToolPaths
{
    /**
     * Every tool resolved off `PATH`, which is the shipped default and what almost every test
     * wants, since it keeps command strings identical to the ones they already assert.
     */
    public static function offPath(): ToolPathResolver
    {
        return self::configured([]);
    }

    /**
     * @param array<string, string> $paths Absolute path per tool, keyed by the
     *        {@see ExternalTool} case value, such as `'ffmpeg'` or `'mediainfo'`. Anything
     *        omitted falls back to `PATH`.
     */
    public static function configured(array $paths): ToolPathResolver
    {
        return self::withManagedTools($paths, ManagedTools::none());
    }

    /**
     * As {@see configured()}, with app-installed copies in play, which is the case that made
     * resolution more than a settings read.
     *
     * @param array<string, string> $paths
     */
    public static function withManagedTools(array $paths, ManagedToolLocations $managedTools): ToolPathResolver
    {
        $settings = self::settings($paths);

        return new ToolPathResolver($settings, ToolAvailabilityFactory::over($settings, $managedTools));
    }

    /**
     * The configuration half on its own, for the locator and the availability probe.
     *
     * @param array<string, string> $paths
     */
    public static function settings(array $paths): ToolPathSettings
    {
        $globalConfig = [];
        $trusted = [];
        foreach ($paths as $tool => $path) {
            $globalConfig[ExternalTool::from($tool)->settingKey()] = $path;
            // These tests are about finding a tool, and ToolPathTrustTest is about trusting one.
            $trusted[] = dirname(trim($path, " \t\"'"));
        }
        $globalConfig['tools.trusted_folders'] = $trusted;

        return new ToolPathSettings(new Config([], self::writeConfigJson($globalConfig)));
    }

    /**
     * The config.json backing one fixture.
     *
     * It outlives the test that asked for it, because the `Config` built on it reads the file
     * when a setting is asked for rather than at construction. {@see TemporaryDirectory} takes
     * the directory away when the process ends.
     *
     * @param array<string, string|list<string>> $globalConfig
     */
    private static function writeConfigJson(array $globalConfig): string
    {
        $path = TemporaryDirectory::create('tool-paths') . '/config.json';

        file_put_contents($path, json_encode(
            ['schema_version' => 2, 'global_config' => $globalConfig],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ));

        return $path;
    }
}
