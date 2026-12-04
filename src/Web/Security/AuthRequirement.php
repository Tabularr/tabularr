<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\SettingsRegistry;

/**
 * Which requests authentication applies to, from the `security_authentication_required`
 * setting. It is Sonarr's "Authentication Required" dropdown.
 *
 * {@see DisabledForLocalAddresses} is only as trustworthy as the client IP behind it,
 * which is why {@see ClientAddress} refuses to believe `X-Forwarded-For` from an
 * untrusted peer. Without that rule, putting any reverse proxy in front of the app
 * would make every request look local and switch authentication off for the whole
 * internet.
 */
enum AuthRequirement: string
{
    /** Everyone authenticates, wherever they are connecting from. */
    case Enabled = 'enabled';

    /** Clients on loopback, RFC1918, link-local or ULA addresses skip the prompt. */
    case DisabledForLocalAddresses = 'disabled_for_local_addresses';

    /**
     * Parses the stored setting string, falling back to the registry default for
     * anything unrecognized, so an unparseable value cannot widen access.
     */
    public static function fromSetting(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? self::tryFrom(SettingsRegistry::defaultFor('security_authentication_required'))
            ?? self::Enabled;
    }

    /** Human label for the Security page dropdown. */
    public function label(): string
    {
        return match ($this) {
            self::Enabled                   => 'Enabled',
            self::DisabledForLocalAddresses => 'Disabled for Local Addresses',
        };
    }
}
