<?php

declare(strict_types=1);

namespace Tests\Support\Config;

use App\Config\Config;
use Override;

/**
 * A {@see Config} that answers the boolean settings a test names and nothing else.
 *
 * The real one loads config.json and opens the settings table in its constructor, which a
 * test about one flag has no use for. This skips that constructor deliberately, so only the
 * `settingBool()` keys passed in are answerable and any other read falls back to the
 * registry default, exactly as the real one does for an unset key.
 */
final class FixedSettingsConfig extends Config
{
    /**
     * @param array<string, bool> $booleans Setting key to the value it reads back as.
     */
    public function __construct(private readonly array $booleans = []) {}

    #[Override]
    public function settingBool(string $key): bool
    {
        return $this->booleans[$key] ?? parent::settingBool($key);
    }
}
