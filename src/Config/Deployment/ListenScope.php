<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Config\SettingsRegistry;

/**
 * Which devices reach a Desktop install's port, from the `server.listen` setting.
 *
 * It decides the Caddyfile's bind on the Windows Desktop shape and the macOS launch agent,
 * where the Server runs for the person at the computer. The Windows Service, the Linux
 * packages and the containers serve every interface whatever it says, because other
 * devices are what they are for. docs/SECURITY.md "Who can connect" states the rule.
 */
enum ListenScope: string
{
    /** Loopback alone, so only this computer connects. The default. */
    case ThisComputer = 'this_computer';

    /** Every interface, allowed only while every visitor from the network signs in. */
    case Network = 'network';

    public const string SETTING = 'server.listen';

    /** The option name the Reachable From dropdown shows. */
    public function label(): string
    {
        return match ($this) {
            self::ThisComputer => 'This Computer Only',
            self::Network      => 'Any Device on the Network',
        };
    }

    /**
     * Parses the stored string, falling back to the registry default for anything
     * unrecognized, so a typo in a hand-edited config.json cannot open the port.
     */
    public static function fromSetting(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? self::tryFrom(SettingsRegistry::defaultFor(self::SETTING))
            ?? self::ThisComputer;
    }
}
