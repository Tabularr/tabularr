<?php

declare(strict_types=1);

namespace App\Config\Cli;

use App\Config\AppDataRoot;
use App\Core\AppVersion;
use App\Core\Files\FolderAccessAdvice;
use App\Core\Lifecycle\ContainerRuntime;
use App\Core\Platform\HostPlatform;

/**
 * What a person types to start a script of `bin/` on this copy of the app.
 *
 * An installed copy has no `php` of its own name. Its bundled runtime runs the script, with the
 * data root and the php.ini the app starts with, as the account the app runs as.
 */
final class ScriptCommand
{
    private function __construct() {}

    /** @return list<string> One line per command, the last of which takes the script's arguments. */
    public static function current(string $script): array
    {
        $runtime = ContainerRuntime::current();

        return self::on(
            HostPlatform::current(),
            $script,
            AppDataRoot::programRoot(),
            AppDataRoot::resolve(),
            AppVersion::isPackaged(),
            $runtime !== null || array_any(FolderAccessAdvice::CONTAINER_MARKERS, static fn(string $marker): bool => is_file($marker)),
            $runtime === ContainerRuntime::Podman || $runtime === ContainerRuntime::PodmanSlirp4netns,
        );
    }

    /** @return list<string> */
    public static function on(HostPlatform $platform, string $script, string $programRoot, string $dataRoot, bool $packaged, bool $container, bool $podman): array
    {
        if ($container) {
            return [($podman ? 'podman' : 'docker') . ' exec --user tabularr tabularr frankenphp php-cli ' . self::shellWord($programRoot . '/bin/' . $script . '.php')];
        }
        if (!$packaged) {
            return ['php bin/' . $script . '.php'];
        }
        if ($platform === HostPlatform::Windows) {
            return [
                '$env:' . AppDataRoot::ENV_VAR . ' = ' . self::powerShellWord($dataRoot),
                '$env:PHPRC = ' . self::powerShellWord($dataRoot . '/runtime/php'),
                '& ' . self::powerShellWord($programRoot . '/runtime/frankenphp/frankenphp.exe') . ' php-cli ' . self::powerShellWord($programRoot . '/bin/' . $script . '.php'),
            ];
        }

        $command = 'env ' . AppDataRoot::ENV_VAR . '=' . self::shellWord($dataRoot)
            . ' PHPRC=' . self::shellWord($programRoot . '/deploy/php.posix.ini')
            . ' ' . self::shellWord($programRoot . '/runtime/frankenphp/frankenphp') . ' php-cli ' . self::shellWord($programRoot . '/bin/' . $script . '.php');

        // A Mac install runs as the person who is signed in.
        return [$platform === HostPlatform::MacOs ? $command : 'sudo -u tabularr ' . $command];
    }

    private static function shellWord(string $path): string
    {
        return preg_match('~^[A-Za-z0-9_.:/-]+$~D', $path) === 1 ? $path : "'" . str_replace("'", "'\\''", $path) . "'";
    }

    private static function powerShellWord(string $path): string
    {
        // PowerShell writes a quote inside single quotes as two.
        return "'" . implode("''", explode("'", strtr($path, '/', '\\'))) . "'";
    }
}
