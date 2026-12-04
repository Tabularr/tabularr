<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\NfoWriteGate;

/** A Config whose {@see NfoWriteGate::SETTING} the test fixes, because a real Config loads a real config.json. */
final class NfoWriteGates
{
    public static function on(): Config
    {
        return self::config(true);
    }

    public static function off(): Config
    {
        return self::config(false);
    }

    /** A Config whose switch reads `$on` and whose other settings read their defaults. */
    public static function config(bool $on): Config
    {
        return new class ($on) extends Config {
            /**
             * @noinspection PhpMissingParentConstructorInspection
             * A real Config loads a real config.json.
             */
            public function __construct(private readonly bool $on) {}

            #[\Override]
            public function settingBool(string $key): bool
            {
                return $key === NfoWriteGate::SETTING ? $this->on : SettingsRegistry::defaultBool($key);
            }
        };
    }
}
