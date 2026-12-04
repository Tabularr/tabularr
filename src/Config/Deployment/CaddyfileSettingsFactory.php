<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Lifecycle\ContainerData;
use App\Core\Lifecycle\DesktopServer;
use App\Core\Utils\PathNormalizer;

/**
 * Reads the `server.*` keys (plus the Mercure keys the hub block needs) off Config into
 * a {@see CaddyfileSettings}.
 *
 * It lives in src/ rather than inside bin/render-caddyfile.php on purpose. The
 * settings-ownership tests treat a registry key src/ never mentions as a switch wired to
 * nothing, which is a fair rule, and reading these keys from a CLI entry point alone would
 * violate it for no good reason. Putting the reading here makes it visible to the same
 * tests that police every other setting, and leaves the entry point doing argument handling
 * and file input and output alone.
 */
final class CaddyfileSettingsFactory
{
    /**
     * The longest socket path in bytes every platform accepts. macOS holds 104 bytes with the
     * terminator, and a longer path fails the admin endpoint and with it the server's start.
     */
    public const int MAX_ADMIN_SOCKET_BYTES = 103;

    public function fromConfig(Config $config): CaddyfileSettings
    {
        // The mercure_* keys are not registry rows. Config exposes them as one value object
        // and MercureSettingsFactory resolves them for the app. The raw config.json values
        // are what belongs in the Caddyfile, because the hub is configured by this file, so
        // an environment or database overlay would describe a different hub from the one
        // being written here.
        $mercure = $config->getMercureConfigDefaults();

        // This uses fileSetting*() rather than setting*(). Every `server.*` key is
        // `store => file`, and the setting*() family resolves through app_settings, so
        // reading that way names config.json's owner while never reading config.json and
        // returns the registry default for each of them no matter what the document says.
        // Worker mode then cannot be switched off. See Config's registry-backed reads for
        // config.json-owned keys.
        $size = WebServerSize::of($config);

        return new CaddyfileSettings(
            workerMode: $config->fileSettingBool('server.worker_mode'),
            workerCount: $size->workers,
            phpThreads: $size->phpThreads,
            memoryLimitMb: $config->fileSettingInt('server.memory_limit_mb'),
            maxExecutionTime: $config->fileSettingInt('server.max_execution_time'),
            port: $config->fileSettingInt('server.port'),
            adminSocket: self::adminSocket(AppDataRoot::adminSocketPath()),
            appRoot: self::appRoot(),
            workerWatch: $config->fileSettingBool('server.worker_watch'),
            mercurePublisherJwt: $mercure->publisherJwtKey,
            mercureSubscriberJwt: $mercure->subscriberJwtKey,
            shutdownGraceSeconds: ContainerData::current() === null
                ? SettingsRegistry::SERVER_SHUTDOWN_GRACE_SECONDS
                : SettingsRegistry::SERVER_SHUTDOWN_GRACE_SECONDS_IN_CONTAINER,
            mercureHistoryPath: PathNormalizer::normalize(AppDataRoot::mercureHistoryPath()),
            loopbackOnly: DesktopServer::runsHere()
                && ListenScope::fromSetting($config->fileSettingString(ListenScope::SETTING)) === ListenScope::ThisComputer,
            // A container's log is what its user reads, so it holds the server's warnings and errors.
            logLevel: ContainerData::current() === null ? 'INFO' : 'WARN',
        );
    }

    /**
     * The directory this code runs from, which is the only folder a Caddyfile it renders may
     * serve. No setting overrides it, because a config.json copied from another install then
     * serves that install's code against this data root. Caddy takes forward slashes on every
     * platform, so the path is normalized.
     */
    private static function appRoot(): string
    {
        return PathNormalizer::normalize(AppDataRoot::programRoot());
    }

    /**
     * The admin socket in the forward slashes Caddy takes, or null when the path is too long
     * for a socket. A data root that deep then runs with the admin endpoint off, so a reload
     * restarts the server and a stop ends its process.
     */
    public static function adminSocket(string $path): ?string
    {
        $normalized = PathNormalizer::normalize($path);

        return strlen($normalized) > self::MAX_ADMIN_SOCKET_BYTES ? null : $normalized;
    }
}
