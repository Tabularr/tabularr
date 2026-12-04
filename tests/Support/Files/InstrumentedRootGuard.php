<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Config\SettingsRegistry;
use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use Override;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;

/**
 * An {@see UnreachableRootGuard} that counts its probes and can report a root as slow.
 *
 * It is the real guard with one seam widened, because a doubled guard answers null to every
 * probe and a caller that reports nothing as present looks correct in every test. The clock
 * is the test's, so a retry window is crossed by setting it rather than by sleeping, and no
 * probe is slow unless {@see answerSlowlyFor()} says its root is.
 */
final class InstrumentedRootGuard extends UnreachableRootGuard
{
    /** How many probes actually reached the filesystem. */
    public int $probes = 0;

    /** @var list<string> Roots whose probes are reported as slow however fast they were. */
    private array $slowRoots = [];

    public function __construct(public readonly SettableMonotonicClock $testClock = new SettableMonotonicClock())
    {
        parent::__construct(
            new SpyLogger(),
            $this->testClock,
            new InProcessDiskQuestions(),
            new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'),
        );
    }

    /** Report every probe under each path's storage root as slow enough to mark it. */
    public function answerSlowlyFor(string ...$paths): void
    {
        foreach ($paths as $path) {
            $this->slowRoots[] = $this->rootOf($path);
        }
    }

    #[Override]
    public function recordProbe(string $path, float $elapsedMs): void
    {
        $this->probes++;

        if (in_array($this->rootOf($path), $this->slowRoots, true)) {
            $elapsedMs = SettingsRegistry::UNREACHABLE_ROOT_SLOW_PROBE_MS + 1;
        }

        parent::recordProbe($path, $elapsedMs);
    }
}
