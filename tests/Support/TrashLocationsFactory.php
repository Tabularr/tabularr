<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\DirectoryWriteAccess;
use App\Core\Files\InProcessPathAnswerPoller;
use App\Core\Files\PathAnswerPoller;
use App\Core\Files\VolumeIdentity;
use App\Library\Cleanup\TrashLocations;
use App\Library\Cleanup\TrashRootJudgment;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FixedDirectoryWriteAccess;

/**
 * Builds the real trash resolver for fixtures with explicit directories and libraries.
 *
 * Every root answers unless a test passes a poller that holds one, and no fstab is read, so
 * the host's own mounts never decide a fixture.
 */
final class TrashLocationsFactory
{
    /** A path no host has, so {@see ConfiguredMounts} reads no configuration. */
    public const string NO_FSTAB = '/nonexistent/tabularr-test-fstab';

    public static function forConfig(
        Config $config,
        ?LibraryRegistry $libraries = null,
        ?DirectoryWriteAccess $access = null,
        ?PathAnswerPoller $poller = null,
        ?ConfiguredMounts $configuredMounts = null,
        ?VolumeIdentity $volumes = null,
    ): TrashLocations {
        return new TrashLocations(
            $config,
            $libraries ?? FixedLibraryRegistry::of([]),
            $access ?? FixedDirectoryWriteAccess::allWritable(),
            $poller ?? new InProcessPathAnswerPoller(),
            new TrashRootJudgment($configuredMounts ?? new ConfiguredMounts(self::NO_FSTAB), $volumes ?? new VolumeIdentity()),
        );
    }
}
