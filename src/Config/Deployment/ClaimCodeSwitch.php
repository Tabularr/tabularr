<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Config\Config;
use App\Config\SettingsRegistry;
use Closure;

/**
 * Whether a new install asks for a claim code before it serves anyone, which it does only when
 * someone turned this switch on.
 *
 * It is off by default, so the first person who opens a new install goes straight into Setup and
 * sets up its sign-in there, as Sonarr, Radarr, Jellyfin, and Emby do. Turned on, a new install
 * waits for the one-time code in `claim-code.txt`, which only an administrator of the computer
 * can read, as docs/SECURITY.md "The optional claim code" says.
 *
 * `bin/provision.php` mints the code before config.json exists, so the switch has to be readable
 * then. The environment variable {@see self::ENV_VAR} is that way, and every installer turns it
 * into one: Windows Setup's `/CLAIMCODE`, and the line a Linux package reads from the file its
 * service reads. While a code waits to be entered, provisioning also stores the switch in config.json as
 * {@see self::SETTING}, so the install keeps waiting for its code after a start that has no such
 * variable. A variable that is not empty wins over the stored value, and the stored value wins over
 * the registry's default. The variable turns the claim code off only when it holds one of the four
 * words for off, and any other value turns it on, because a person who sets the variable wants the
 * claim code and off is the open state, so a mistyped value fails closed.
 *
 * It stays extension-free, because provisioning runs on a bare bundle with no php.ini.
 */
final readonly class ClaimCodeSwitch
{
    /** The environment variable that turns the claim code on or off before the first start. */
    public const string ENV_VAR = 'TABULARR_CLAIM_CODE';

    /** The config.json key that keeps the switch once provisioning has minted a code. */
    public const string SETTING = 'security_claim_code';

    /**
     * The words that turn the switch on, and those that turn it off, in any case. A stored value
     * is read only as one of these words, and a variable that holds none of them turns it on.
     */
    private const array ON = ['1', 'true', 'yes', 'on'];
    private const array OFF = ['0', 'false', 'no', 'off'];

    /** @param Closure(): mixed $stored reads the stored value, or null when there is none */
    public function __construct(private Closure $stored) {}

    /** The switch of the running app, whose stored value is in config.json. */
    public static function forConfig(Config $config): self
    {
        return new self(static fn(): bool => $config->fileSettingBool(self::SETTING));
    }

    /** Whether a new install asks for a claim code. */
    public function isOn(): bool
    {
        return self::decide(($this->stored)());
    }

    /**
     * Whether the switch is on, given the value stored in config.json, which is null before the
     * file exists or when it does not name the switch.
     */
    public static function decide(mixed $stored): bool
    {
        // getenv() answers false for a variable that is not set, which is no answer, not off.
        $variable = getenv(self::ENV_VAR);

        return self::variable(is_string($variable) ? $variable : null)
            ?? self::word($stored)
            ?? SettingsRegistry::defaultBool(self::SETTING);
    }

    /**
     * What the variable holds when it is set to something that is none of the eight words, which
     * turns the claim code on, or null when it is unset, empty, or one of the words. The value is
     * cut to 40 characters and holds only printable ASCII, because provisioning prints it to an
     * administrator's terminal.
     */
    public static function unlistedVariable(): ?string
    {
        $variable = getenv(self::ENV_VAR);
        if (!is_string($variable) || trim($variable) === '' || self::word($variable) !== null) {
            return null;
        }
        $printable = '';
        foreach (str_split(trim($variable)) as $byte) {
            $printable .= ord($byte) >= 0x20 && ord($byte) < 0x7F && $byte !== '"' ? $byte : '?';
        }

        return substr($printable, 0, 40);
    }

    /**
     * What the variable says: null when it is unset or empty, false for one of the words for off,
     * and true for anything else.
     */
    private static function variable(?string $value): ?bool
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return self::word($value) ?? true;
    }

    /** True or false for a word this class reads, and null for anything else, an empty value included. */
    private static function word(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $word = strtolower(trim((string) $value));

        return in_array($word, self::ON, true) ? true : (in_array($word, self::OFF, true) ? false : null);
    }
}
