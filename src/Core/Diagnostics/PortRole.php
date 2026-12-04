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
     * What to do about a clash, as short lines that read on from each other.
     *
     * Each line fits a terminal and the window, which wraps a longer one at about 48 letters. On
     * Windows one line says who may open config.json, because beside an administrator Setup leaves
     * it to the account the app runs as, and the lines after the start name the firewall rule Setup
     * added and give the command that moves it to the new port, on a line of its own that the window
     * wraps, so it is copied whole.
     *
     * @return list<string>
     */
    public function remedies(string $configPath, int $port): array
    {
        $free = $port < 65535 ? $port + 1 : $port - 1;
        $lines = [
            'Close it, or give Tabularr another port:',
            sprintf('set "%s" to a free one, such as %d, in', $this->settingKey(), $free),
            $configPath . ',',
        ];
        $windows = PathNormalizer::isWindowsPath(PathNormalizer::toUnix($configPath));
        if ($windows) {
            $lines[] = 'as an administrator if Windows refuses to open it,';
        }
        $lines[] = 'then start Tabularr again.';
        if ($windows) {
            // The rule Setup added in deploy\windows\firewall-rule.ps1 stays on the old port until the
            // installer runs again. The command stays on one line, so it is copied whole.
            array_push(
                $lines,
                'If other devices on your network use Tabularr,',
                'the Windows Firewall rule named Tabularr has to',
                'allow the new port. Running the installer again',
                sprintf('moves it, or, for port %d, an administrator', $free),
                'runs this command in PowerShell:',
                sprintf('Set-NetFirewallRule -DisplayName Tabularr -LocalPort %d', $free),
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
