<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\SettingsRegistry;

/**
 * How the browser proves who it is, from the `security_authentication_method` setting.
 *
 * It is modeled on Sonarr's Authentication dropdown, with {@see None} kept on the menu.
 * An upgrade of an install that predates the user concept has to land without locking
 * the user out, and a single-user LAN deployment is a legitimate place to run with
 * authentication off. The Security page nags while it is selected.
 */
enum AuthMethod: string
{
    /** A login page and a session cookie. The default choice for a new setup. */
    case Forms = 'forms';

    /** HTTP Basic, the browser's own popup, with the same credential and session afterwards. */
    case Basic = 'basic';

    /** Disabled. Every request is allowed through, and no login page exists. */
    case None = 'none';

    /**
     * Parse the stored setting string, falling back to the registry default for
     * anything unrecognized.
     *
     * The fallback is the registry default rather than {@see None}, so a typo in a
     * hand-edited config.json is not a way to turn authentication off. It resolves to
     * `none` only while the catalog declares that, and it follows a change there.
     */
    public static function fromSetting(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? self::tryFrom(SettingsRegistry::defaultFor('security_authentication_method'))
            ?? self::None;
    }

    /** Whether this method gates anything at all. */
    public function isEnabled(): bool
    {
        return $this !== self::None;
    }

    /** Human label for the Security page dropdown. */
    public function label(): string
    {
        return match ($this) {
            self::Forms => 'Forms (Login Page)',
            self::Basic => 'Basic (Browser Popup)',
            self::None  => 'None (Disabled)',
        };
    }
}
