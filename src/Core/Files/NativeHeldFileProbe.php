<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;

/**
 * {@see HeldFileProbe} through one `fopen()` of the file on Windows, and no open elsewhere.
 *
 * PHP maps the open's `ERROR_SHARING_VIOLATION` to `EAGAIN` and `ERROR_ACCESS_DENIED` to
 * `EACCES`, so the warning a failed open leaves tells a held file from a denied one. No other
 * error a file open returns maps to `EAGAIN`. A POSIX lock is advisory and never refuses an
 * open, so a POSIX host answers false without opening the file.
 */
final class NativeHeldFileProbe implements HeldFileProbe
{
    /** The C runtime's text for `EAGAIN`, which ends PHP's warning for a sharing violation. */
    public const string SHARING_VIOLATION_TEXT = 'Resource temporarily unavailable';

    private readonly HostPlatform $platform;

    public function __construct(?HostPlatform $platform = null)
    {
        $this->platform = $platform ?? HostPlatform::current();
    }

    public function isHeldWithoutReadSharing(string $path): bool
    {
        if (!$this->platform->isWindows()) {
            return false;
        }

        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle !== false) {
            fclose($handle);

            return false;
        }

        return self::namesASharingViolation(error_get_last()['message'] ?? '');
    }

    /** Whether the warning a failed `fopen()` left names a sharing violation. */
    public static function namesASharingViolation(string $openWarning): bool
    {
        return str_ends_with(rtrim($openWarning), self::SHARING_VIOLATION_TEXT);
    }
}
