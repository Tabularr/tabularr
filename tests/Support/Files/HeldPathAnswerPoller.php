<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Files\PathAnswerPoller;
use App\Core\Files\PathSilences;
use Override;

/**
 * A {@see PathAnswerPoller} a test can hold, standing in for a share that does not answer.
 *
 * A held path stays silent until the test releases it, and its open question is kept across
 * calls the way the real poller keeps its child, so a path released while its question is open
 * answers late on the next call. An unstarted path comes back unchecked, as
 * one whose child did not start in time. Every other path answers at once. It counts
 * the questions it opened per path, which is what proves a silent path is never asked twice
 * at once.
 */
final class HeldPathAnswerPoller implements PathAnswerPoller
{
    /** @var array<string, int> The questions opened per path. */
    public array $opened = [];

    /** @var list<array{paths: list<string>, wait: float}> */
    public array $calls = [];

    public int $closes = 0;

    /** @var array<string, float> Each held path with the seconds it reports itself silent for. */
    private array $held = [];

    /** @var array<string, true> The paths whose child does not start. */
    private array $unstarted = [];

    /** @var array<string, true> The held paths with a question open. */
    private array $open = [];

    /** @var array<string, true> The paths whose every question ends late. */
    private array $late = [];

    public function hold(string $path, float $silentSeconds = 3.0): void
    {
        $this->held[$path] = $silentSeconds;
    }

    public function release(string $path): void
    {
        unset($this->held[$path], $this->unstarted[$path], $this->late[$path]);
    }

    /**
     * Has every question about `$path` end late until the test releases it, as on a share a
     * Linux CIFS client has marked down, where each stat fails after the pass stopped waiting.
     */
    public function answerLate(string $path): void
    {
        unset($this->held[$path]);
        $this->late[$path] = true;
    }

    /** Leaves `$path` unchecked until the test releases it. */
    public function leaveUnstarted(string $path): void
    {
        $this->unstarted[$path] = true;
    }

    #[Override]
    public function silentPaths(array $paths, float $waitSeconds): PathSilences
    {
        $this->calls[] = ['paths' => $paths, 'wait' => $waitSeconds];
        $silent = [];
        $unchecked = [];
        $late = [];
        foreach ($paths as $path) {
            if (isset($this->unstarted[$path])) {
                $unchecked[$path] = true;
                continue;
            }
            if (isset($this->late[$path])) {
                $late[$path] = true;
                unset($this->open[$path]);
                continue;
            }
            if (!isset($this->open[$path])) {
                $this->opened[$path] = ($this->opened[$path] ?? 0) + 1;
            }
            if (!isset($this->held[$path])) {
                if (isset($this->open[$path])) {
                    $late[$path] = true;
                }
                unset($this->open[$path]);
                continue;
            }
            $this->open[$path] = true;
            $silent[$path] = $this->held[$path];
        }

        return new PathSilences($silent, $unchecked, $late);
    }

    #[Override]
    public function close(): void
    {
        $this->closes++;
        $this->open = [];
    }
}
