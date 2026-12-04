<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\WindowsLongPath;
use App\Library\Files\MediaFileScopeRepository;

/**
 * Of the `/etc/fstab` mount points with nothing mounted on them, the ones whose indexed files
 * are not there, which a scan treats as storage that went away.
 *
 * A mount point holding three quarters of its indexed files holds them, whatever fstab says.
 * That is a stale or `noauto` line over a folder now used directly, or a line under a share
 * mounted by hand at a parent folder. Measured on Debian 13 on 2026-11-11: without this, both
 * libraries were refused on every scan, so no new file was indexed and no deletion was caught.
 */
final class UnmountedSharePoints
{
    /** How many indexed files under a mount point are looked for. */
    public const int SAMPLE_SIZE = 16;

    private function __construct() {}

    /**
     * The points of `$unmounted` that do not hold their indexed files. A point with nothing
     * indexed under it is one, so a first scan of a share that is not mounted is refused too.
     *
     * @param list<string> $unmounted From {@see \App\Core\Files\ConfiguredMounts::unmountedPoints()}.
     * @param (\Closure(string): bool)|null $exists Whether a file is on disk.
     * @return list<string>
     */
    public static function withoutTheirFiles(
        array $unmounted,
        MediaFileScopeRepository $mediaFileScopeRepository,
        LoggerInterface $logger,
        ?\Closure $exists = null,
    ): array {
        $exists ??= static fn(string $path): bool => file_exists(WindowsLongPath::forPhp($path));

        return array_values(array_filter(
            $unmounted,
            static fn(string $point): bool => !self::holdsIndexedFiles($point, $mediaFileScopeRepository, $logger, $exists),
        ));
    }

    /**
     * Whether three quarters of a spread sample of the files indexed under `$point` are on disk.
     * A share's own files never are while it is unmounted, though a program can write some back
     * under their old names. A failed read keeps the point, which keeps its rows.
     *
     * @param \Closure(string): bool $exists
     */
    private static function holdsIndexedFiles(
        string $point,
        MediaFileScopeRepository $mediaFileScopeRepository,
        LoggerInterface $logger,
        \Closure $exists,
    ): bool {
        $result = $mediaFileScopeRepository->spreadLiveFilePathsUnderPath($point, self::SAMPLE_SIZE);
        if ($result->isFailure()) {
            $logger->error(
                'Could not read the files indexed under ' . $point . ': ' . $result->getMessage()
                . '. Treating it as a share that is not mounted.',
                LogCategory::forClass(self::class),
            );

            return false;
        }

        $sample = $result->getValue();
        if ($sample === []) {
            return false;
        }

        return count(array_filter($sample, $exists)) * 4 >= count($sample) * 3;
    }
}
