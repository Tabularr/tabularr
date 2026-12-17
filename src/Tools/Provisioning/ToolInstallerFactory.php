<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Config\Config;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\FileLogSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\Core\Utils\ResultHandler;

/**
 * Assembles a {@see ToolInstaller} with the real collaborators, without a container.
 *
 * It exists for `bin/install-tool.php`, which runs during installation, before config.json
 * exists, before the database is created and before any container can be built. That script
 * cannot ask the container for an installer, and a bare `new ToolInstaller(...)` in it would
 * be a service-locator-shaped hole in the DI rule for later callers to copy.
 *
 * The wiring therefore lives here in one named place. An entry point calls
 * {@see self::default()}, the web application resolves `ToolInstaller` from the container,
 * and both get the same object graph. A booted app uses the container; this is the
 * composition root for the pre-boot case.
 */
final class ToolInstallerFactory
{
    /** The installer as the CLI and the setup checkbox need it: real network, and real 7-Zip or tar. */
    public static function default(?string $logPath = null): ToolInstaller
    {
        // The bundled defaults provide log formatting without loading an installation's config or database.
        $config = new Config([], dirname(__DIR__, 2) . '/Config/.config.json.template');
        $runOptions = $config->runOptions();
        $pid = getmypid();
        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Info,
            new LogClock($config),
            'install-tool',
            $pid === false ? 0 : $pid,
            new ConsoleSink($runOptions, false),
            [new FileLogSink(new \App\Core\Utils\SystemMonotonicClock(), $config, $runOptions, $logPath ?? $config->getLogFile())],
        );

        return new ToolInstaller(
            new CurlToolDownloader($logger),
            new HostArchiveExtractor(new SevenZipExtractor(), new TarExtractor()),
            new ResultHandler($logger),
        );
    }
}
