<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\LibraryPathMatcher;
use App\Core\Files\FolderListing;
use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use App\Core\Utils\SystemMonotonicClock;

/**
 * Watches a Mac library on a volume under `/Volumes` for a while before its emptied folders
 * count as deletions.
 *
 * A Mac's SMB client keeps answering from its cache after the server goes silent. Measured on
 * macOS 27 on 2026-11-11 against a Samba share cut at its server: for about 30 s everything
 * reads as before. A folder the client has not cached then lists nothing with no error, its
 * files answer "No such file or directory", and the library folder still lists its cached
 * entries for up to 30 s more, after which it lists nothing and the share unmounts. A scan that
 * ended inside that window took 4,810 of 5,000 files to missing, stopped only by the bulk
 * deletion guard. So a library whose missing files sit in a folder that is there and lists
 * nothing is asked again until it stops listing or the patience runs out.
 */
final class VolumeSettleWait
{
    /** Longer than the measured stretch in which a silent share's library folder still lists from cache. */
    public const float PATIENCE_SECONDS = 40.0;

    public const float POLL_SECONDS = 2.0;

    /**
     * @param bool $mac Whether this host is a Mac. Nowhere else does a share answer this way.
     * @param \Closure(string): bool $listsNothing Whether a folder is there and lists no entry.
     * @param \Closure(string): bool $holdsEntries Whether a folder opens and lists an entry.
     * @param \Closure(): float $now Monotonic seconds.
     * @param \Closure(float): void $sleep
     * @param string $volumes Where the Mac mounts volumes. A fixture folder under test.
     */
    public function __construct(
        private readonly bool $mac,
        private readonly \Closure $listsNothing,
        private readonly \Closure $holdsEntries,
        private readonly \Closure $now,
        private readonly \Closure $sleep,
        private readonly float $patienceSeconds = self::PATIENCE_SECONDS,
        private readonly string $volumes = PathReachability::MAC_VOLUMES,
    ) {}

    /** The real filesystem, platform and clock. */
    public static function system(): self
    {
        $holdsEntries = static function (string $directory): bool {
            $handle = @opendir(WindowsLongPath::forPhp($directory));
            if ($handle === false) {
                return false;
            }
            try {
                while (($entry = FolderListing::read($handle)) !== false) {
                    if ($entry !== '.' && $entry !== '..') {
                        return true;
                    }
                }
            } finally {
                closedir($handle);
            }

            return false;
        };

        $clock = new SystemMonotonicClock();

        return new self(
            HostPlatform::current() === HostPlatform::MacOs,
            static fn(string $folder): bool => is_dir($folder) && !$holdsEntries($folder),
            $holdsEntries,
            static fn(): float => $clock->now(),
            static function (float $seconds): void {
                usleep((int) ($seconds * 1_000_000));
            },
        );
    }

    /**
     * The library paths under `/Volumes` holding a missing file whose own folder is there and
     * lists nothing. Empty on any other platform, and for a library on the Mac's own disk.
     *
     * @param list<string> $missingPaths
     * @param iterable<\App\Config\Model\Library> $libraries
     * @return list<string>
     */
    public function watchedLibraryPaths(array $missingPaths, iterable $libraries): array
    {
        if (!$this->mac) {
            return [];
        }

        /** @var array<string, bool> $folders */
        $folders = [];
        /** @var array<string, true> $watched */
        $watched = [];
        foreach ($missingPaths as $path) {
            $owner = LibraryPathMatcher::match($libraries, $path);
            if ($owner === null) {
                continue;
            }
            $anchor = PathNormalizer::normalize($owner->path);
            if (isset($watched[$anchor]) || !str_starts_with($anchor, PathNormalizer::normalize($this->volumes) . '/')) {
                continue;
            }
            $folder = PathNormalizer::normalize(dirname($path));
            $folders[$folder] ??= ($this->listsNothing)($folder);
            if ($folders[$folder]) {
                $watched[$anchor] = true;
            }
        }

        return array_keys($watched);
    }

    /**
     * Of these library paths, the ones that stop listing entries within the patience. Each is
     * asked every {@see POLL_SECONDS}, and the wait ends early once every one has stopped.
     *
     * @param list<string> $libraryPaths
     * @return list<string>
     */
    public function stoppedListing(array $libraryPaths): array
    {
        $stopped = [];
        $deadline = ($this->now)() + $this->patienceSeconds;
        while (true) {
            foreach ($libraryPaths as $path) {
                if (!isset($stopped[$path]) && !($this->holdsEntries)($path)) {
                    $stopped[$path] = true;
                }
            }
            if (count($stopped) === count($libraryPaths) || ($this->now)() >= $deadline) {
                return array_keys($stopped);
            }
            ($this->sleep)(self::POLL_SECONDS);
        }
    }
}
