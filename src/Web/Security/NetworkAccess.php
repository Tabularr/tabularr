<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\SettingsRegistry;

/**
 * Which networks the app serves, from the `security_network_access` setting.
 *
 * A client outside the local network is served only under {@see Anywhere}, and a browser
 * there only while a password is set. {@see NetworkAccessGuard} applies the rule, and
 * docs/SECURITY.md "Network access" states it.
 */
enum NetworkAccess: string
{
    /** Clients on the local network or an allowed network. The default. */
    case LocalOnly = 'local_only';

    /** Every client, with a browser outside the local network signing in. */
    case Anywhere = 'anywhere';

    /** The option name the Network Access dropdown shows. */
    public function label(): string
    {
        return match ($this) {
            self::LocalOnly => 'Local Network Only',
            self::Anywhere  => 'Anywhere',
        };
    }

    /**
     * Parses the stored setting string, falling back to the registry default for anything
     * unrecognized, so a typo in a hand-edited config.json cannot widen access.
     */
    public static function fromSetting(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? self::tryFrom(SettingsRegistry::defaultFor('security_network_access'))
            ?? self::LocalOnly;
    }
}
