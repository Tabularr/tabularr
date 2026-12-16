<?php

declare(strict_types=1);

namespace Tests\Support\Config;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Config\Model\MountMap;
use App\Config\Model\NamingFormat;
use App\Core\Files\FileNameShortener;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\WholeWordShortener;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\MountMapResolver;
use Override;
use Tests\Support\Logging\SpyLogger;

/**
 * A {@see Config} that answers the long-name settings and the mount map a test names.
 *
 * It skips the real constructor, as {@see FixedSettingsConfig} does, so any other string or
 * int read falls back to the registry default.
 */
final class FixedLongNameConfig extends Config
{
    /** @param array<string, string> $strings Setting key to the value it reads back as. */
    public function __construct(
        private array $strings = [],
        private int $windowsPathLimit = 259,
        private readonly MountMap $mounts = new MountMap([]),
    ) {}

    /** A policy over the given mode, which is a stored value such as `refuse` or `auto`. */
    public static function policy(string $mode = 'fit_file_names', int $windowsPathLimit = 259, ?LoggerInterface $logger = null): LongNamePolicy
    {
        return self::policyOver(new self(['library.long_names' => $mode], $windowsPathLimit), HostPlatform::Linux, $logger);
    }

    /**
     * A policy over this config on the given host, for a test that changes a setting between calls.
     * `$format` is the naming format the library gives every file, or null for files of no series.
     */
    public static function policyOver(self $config, HostPlatform $platform, ?LoggerInterface $logger = null, ?NamingFormat $format = null): LongNamePolicy
    {
        return new LongNamePolicy(
            $config,
            new AutomaticSettings(platform: $platform),
            new MountMapResolver($config, $logger ?? new SpyLogger(), $platform),
            new FixedNamingFormat($format),
            new FileNameShortener($platform),
            new WholeWordShortener($platform),
        );
    }

    /** Changes a stored string, as a save from the settings page does. */
    public function store(string $key, string $value): void
    {
        $this->strings[$key] = $value;
    }

    /** Changes the stored Windows Path Limit. */
    public function storeWindowsPathLimit(int $limit): void
    {
        $this->windowsPathLimit = $limit;
    }

    #[Override]
    public function settingString(string $key): string
    {
        return $this->strings[$key] ?? parent::settingString($key);
    }

    #[Override]
    public function settingInt(string $key): int
    {
        return $key === 'library.windows_path_limit' ? $this->windowsPathLimit : parent::settingInt($key);
    }

    #[Override]
    public function getMountMap(): MountMap
    {
        return $this->mounts;
    }
}
