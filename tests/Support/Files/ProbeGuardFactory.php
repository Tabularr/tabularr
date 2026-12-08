<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Config\SettingsRegistry;
use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/**
 * Builds an {@see UnreachableRootGuard} for a test that is not about the bound itself.
 *
 * It is a real guard rather than a double, because a stubbed one answers null to every
 * probe and a caller that then reports nothing as present looks correct in every test.
 * The clock is frozen, so no probe is ever slow enough to mark its root, and the mount
 * table names a file no host has, which is the shape Windows is in anyway.
 *
 * {@see \Tests\Unit\Core\Files\UnreachableRootGuardTest} owns the marking behavior.
 */
final class ProbeGuardFactory
{
    /** A guard that probes everything, because nothing it measures is ever slow. */
    public static function probesEverything(): UnreachableRootGuard
    {
        return new UnreachableRootGuard(
            new SpyLogger(),
            new SettableMonotonicClock(),
            new \Tests\Support\Files\InProcessDiskQuestions(),
            new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'),
        );
    }

    /**
     * A guard whose share `$share`, a UNC root such as `//nas/media`, gives no answer, as one
     * whose server went silent gives none within the patience. Every other path is answered.
     * `$disk`, when given, records each share the guard asked.
     */
    public static function silentShare(string $share, InProcessDiskQuestions $disk = new InProcessDiskQuestions()): UnreachableRootGuard
    {
        $disk->hold($share);

        return new UnreachableRootGuard(
            new SpyLogger(),
            new SettableMonotonicClock(),
            $disk,
            new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'),
        );
    }

    /**
     * A guard that has given up on the storage behind each of `$paths`, which is the state a
     * dead share puts it in.
     *
     * It is built by telling a real guard that a question about each path got no answer in
     * time rather than by doubling the answer, so the caller under test meets the object
     * production hands it and the marking rule stays the production one.
     */
    public static function skipping(string ...$paths): UnreachableRootGuard
    {
        $guard = self::probesEverything();
        foreach ($paths as $path) {
            $guard->recordChildProbe($path, SettingsRegistry::UNREACHABLE_ROOT_SLOW_PROBE_MS + 1);
        }

        return $guard;
    }
}
