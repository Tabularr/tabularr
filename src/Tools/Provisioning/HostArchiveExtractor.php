<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;

/**
 * The extractor this machine has: the bundled 7-Zip on Windows, and the system's `tar` on Linux
 * and macOS, which have no bundled 7-Zip.
 */
final class HostArchiveExtractor implements ArchiveExtractor
{
    private readonly HostPlatform $platform;

    public function __construct(
        private readonly SevenZipExtractor $sevenZip,
        private readonly TarExtractor $tar,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    public function extract(string $archivePath, string $destinationDir): Result
    {
        return $this->platform->isWindows()
            ? $this->sevenZip->extract($archivePath, $destinationDir)
            : $this->tar->extract($archivePath, $destinationDir);
    }
}
