<?php

declare(strict_types=1);

namespace App\Web\Config;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;

/** Reads hydrated settings with the normalization used by web preferences. */
final class WebSettingsReader
{
    public function __construct(private readonly Config $config) {}

    /** Returns the repository-cast value, preserving an absent value as null. */
    public function storedValue(string $key): mixed
    {
        return $this->config->getDatabaseSetting($key);
    }

    /** Reads a registered string with its registry fallback and trims stored text. */
    public function string(string $key): string
    {
        return $this->operationalString($key, SettingsRegistry::defaultFor($key));
    }

    /** Reads an operational string with the control's fallback and trims stored text. */
    public function operationalString(string $key, string $default): string
    {
        $value = $this->storedValue($key);
        return $value === null || $value === '' ? $default : trim(Cast::toString($value));
    }

    /** Reads a registered boolean with its registry fallback. */
    public function bool(string $key): bool
    {
        return $this->operationalBool($key, SettingsRegistry::defaultBool($key));
    }

    /** Recognizes true spellings and treats any other stored value as false. */
    public function operationalBool(string $key, bool $default): bool
    {
        $value = $this->storedValue($key);
        if ($value === null) {
            return $default;
        }
        return in_array(strtolower(trim(Cast::toString($value))), ['1', 'true', 'yes', 'on'], true);
    }

    /** Reads a registered integer with its registry fallback. */
    public function int(string $key): int
    {
        $default = SettingsRegistry::defaultInt($key);
        return Cast::toInt($this->storedValue($key) ?? $default, $default);
    }

    /** Uses the registered default when the stored integer is not positive. */
    public function positiveInt(string $key): int
    {
        $value = $this->int($key);
        return $value > 0 ? $value : SettingsRegistry::defaultInt($key);
    }
}
