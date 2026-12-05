<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Utils\PathNormalizer;

/**
 * What a port the app needs is for, which decides what the user does about a clash.
 *
 * The web server is the one TCP port. Caddy's admin endpoint is a socket in the runtime
 * folder, so it holds no port that can clash.
 */
enum PortRole: string
{
    /** The port the app serves HTTP on, from `server.port`. */
    case WebServer = 'web';

    /**
     * What to do about a clash: the list item that gives Tabularr another port, with the path of
     * config.json on a line of its own below it, in the layout {@see PortConflictReport} describes.
     *
     * Each sentence stands whole on its line, and the reader wraps it at its own width. On Windows
     * the item says who may open config.json, because beside an administrator Setup leaves it to
     * the account the app runs as, and a paragraph after the list names the firewall rule Setup
     * added and gives the command that moves it to the new port, on a line of its own, so it is
     * copied whole.
     *
     * @return list<string>
     */
    public function remedies(string $configPath, int $port): array
    {
        $free = $port < 65535 ? $port + 1 : $port - 1;
        $windows = PathNormalizer::isWindowsPath(PathNormalizer::toUnix($configPath));
        $lines = [
            sprintf(
                '- Give Tabularr another port. Set "%s" to a free one, such as %d, in this file, %sand then start Tabularr again:',
                $this->settingKey(),
                $free,
                $windows ? 'as an administrator if Windows refuses to open it, ' : '',
            ),
            '    ' . $configPath,
        ];
        if ($windows) {
            // The rule Setup added in deploy\windows\firewall-rule.ps1 stays on the old port until the
            // installer runs again. The command stands on a line of its own, so it is copied whole.
            array_push(
                $lines,
                '',
                'If other devices on your network use Tabularr, the Windows Firewall rule named Tabularr has to allow the new port. Running the installer again moves it, or an administrator runs this command in PowerShell:',
                sprintf('    Set-NetFirewallRule -DisplayName Tabularr -LocalPort %d', $free),
            );
        }

        return $lines;
    }

    /** The setting that moves the app to another port. */
    private function settingKey(): string
    {
        return match ($this) {
            self::WebServer => 'server.port',
        };
    }
}
