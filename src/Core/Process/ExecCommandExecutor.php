<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Platform\HostPlatform;

/**
 * The production {@see CommandExecutor}, which reads the command from a pipe.
 *
 * Of the output the last {@see SettingsRegistry::TOOL_STDERR_KEEP_BYTES} are kept, because a
 * program that reads a damaged file can write without end. A pipe takes no environment, so the
 * command runs with the locale {@see CommandRunner::localeEnvironment()} gives every other
 * child exported ahead of it.
 */
final class ExecCommandExecutor implements CommandExecutor
{
    public function execute(string $command): array
    {
        $started = hrtime(true);
        $pipe = @popen(self::withLocale($command, getenv(), HostPlatform::current()->isWindows()), 'rb');
        if ($pipe === false) {
            return ['output' => '', 'exitCode' => -1, 'seconds' => 0.0];
        }
        $output = '';
        while (($chunk = fread($pipe, 65536)) !== false && $chunk !== '') {
            $output .= $chunk;
            if (strlen($output) > 2 * SettingsRegistry::TOOL_STDERR_KEEP_BYTES) {
                $output = substr($output, -SettingsRegistry::TOOL_STDERR_KEEP_BYTES);
            }
        }
        $exitCode = pclose($pipe);

        return [
            'output'   => rtrim(str_replace("\r\n", "\n", $output)),
            'exitCode' => $exitCode,
            'seconds'  => (hrtime(true) - $started) / 1e9,
        ];
    }

    /**
     * The command with each locale variable {@see CommandRunner::localeEnvironment()} fills in
     * exported ahead of it, so every command in the line reads it.
     *
     * A task worker started from a page inherits the server's environment, and a Mac's launch
     * agent sets neither `LC_ALL` nor `LANG`. Measured on macOS 27, mediainfo then wrote a name
     * holding ★ or 語 as bytes that are not UTF-8, so its JSON could not be stored. Linux's
     * mediainfo 25.04 wrote UTF-8 under every locale.
     *
     * @param array<string, string> $environment This process's environment.
     */
    public static function withLocale(string $command, array $environment, bool $windowsHost): string
    {
        return self::localeExports($environment, $windowsHost) . $command;
    }

    /**
     * The `export` that sets each locale variable {@see CommandRunner::localeEnvironment()}
     * fills in, ending in `; `, or `''` when it fills in none. The values are the rule's own
     * `C.UTF-8`, so they need no quoting.
     *
     * @param array<string, string> $environment This process's environment.
     */
    public static function localeExports(array $environment, bool $windowsHost): string
    {
        $resolved = CommandRunner::localeEnvironment(null, static fn(): array => $environment, $windowsHost) ?? $environment;
        $exports = [];
        foreach (['LC_ALL', 'LANG'] as $name) {
            $value = $resolved[$name] ?? '';
            if ($value !== ($environment[$name] ?? '')) {
                $exports[] = $name . '=' . $value;
            }
        }

        return $exports === [] ? '' : 'export ' . implode(' ', $exports) . '; ';
    }
}
