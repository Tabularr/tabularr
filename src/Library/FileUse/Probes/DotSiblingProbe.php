<?php

declare(strict_types=1);

namespace App\Library\FileUse\Probes;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Process\WindowsLongPath;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseVerdict;

/**
 * Detects a prefixed sibling an encoder writing alongside the original leaves in place.
 *
 * The prefix is configurable and the check is disabled by default. It costs one
 * `file_exists()` when enabled. It catches an in-flight encode whose output is the sibling,
 * which the mtime probe does not see on the original.
 *
 * The sibling path is built from `dirname()`, the configured prefix and `basename()`.
 */
final class DotSiblingProbe implements FileUseProbe
{
    private const string SOURCE = 'encoder temp file';

    public function __construct(private readonly ?Config $config = null) {}

    #[\Override]
    public function probe(string $path): FileUseVerdict
    {
        $enabled = $this->config?->settingBool('tasks.file_use.encoder_sibling_enabled')
            ?? SettingsRegistry::defaultBool('tasks.file_use.encoder_sibling_enabled');
        if (!$enabled) {
            return FileUseVerdict::free(self::SOURCE);
        }

        $prefix = $this->config?->settingString('tasks.file_use.encoder_sibling_prefix')
            ?? SettingsRegistry::defaultFor('tasks.file_use.encoder_sibling_prefix');
        if (!self::validPrefix($prefix)) {
            return FileUseVerdict::free(self::SOURCE);
        }

        $sibling = dirname($path) . DIRECTORY_SEPARATOR . $prefix . basename($path);

        if (file_exists(WindowsLongPath::forPhp($sibling))) {
            return FileUseVerdict::inUse(self::SOURCE, 'an encoder is writing "' . basename($sibling) . '" beside it', FileUseCause::EncoderSibling);
        }

        return FileUseVerdict::free(self::SOURCE);
    }

    /** Accept one filename character that is valid on Windows and POSIX filesystems. */
    public static function validPrefix(string $prefix): bool
    {
        return preg_match('/\A[^<>:"\/\\\\|?*\x00-\x1F]\z/u', $prefix) === 1;
    }
}
