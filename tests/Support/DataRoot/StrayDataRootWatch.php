<?php

declare(strict_types=1);

namespace Tests\Support\DataRoot;

/**
 * Watches `<checkout>/data` for the length of a test run.
 *
 * Only creation is a finding. A checkout that already has a data root when the run starts is a
 * normal development install (see docs/DATA_DIRECTORY.md) and must not fail anybody's build.
 * What must never happen is a suite conjuring one, because the result is a checkout that serves
 * an empty database without saying so.
 *
 * Each stray tree is deleted again as soon as it is attributed, which is what makes the guard
 * diagnostic. Without it the first offender masks every other one, because the directory is
 * already there and nobody else looks guilty, and the next run sees it as already present at
 * the start, stays quiet, and hands the regression a permanent hiding place. Deleting only ever
 * touches a directory this run created, because a pre-existing root is recognized up front and
 * never written to.
 */
final class StrayDataRootWatch
{
    /** True while the guarded path is known to exist and has already been accounted for. */
    private bool $accountedFor;

    /**
     * True while the directory standing at the guarded path is one this run was attributed.
     *
     * It is the sole license to delete. A root that was already there when this process started
     * is either a developer's install or a sibling process's stray root, and neither is ours to
     * remove.
     */
    private bool $ownedByThisRun = false;

    /** @var list<string> test ids, in the order each created the root */
    private array $offenders = [];

    /** @var list<string> every top-level name seen inside a stray root */
    private array $entries = [];

    public function __construct(private readonly string $path)
    {
        // Seeded, not latched. A root standing as this process starts is not this process's
        // doing, so nobody is blamed for it, but the watch stays armed and re-arms the moment
        // that directory goes away.
        //
        // A readonly `existedAtStart` that returned early on it forever is correct for one
        // process and wrong for ten sharing a checkout. Under Infection, a mutant process that
        // happens to start while another's stray root is standing reads it as a developer
        // install and stays silent for the rest of its life, including for roots it goes on to
        // create itself. That makes the finding load-dependent and its attribution a lottery
        // (trap 24). Re-arming on disappearance costs nothing on a real dev checkout, where the
        // root never disappears.
        $this->accountedFor = is_dir($this->path);
    }

    /** Called after every test. Whoever finds the root absent and then present owns it. */
    public function observe(?string $testId): void
    {
        if (!is_dir($this->path)) {
            $this->accountedFor  = false;
            $this->ownedByThisRun = false;

            return;
        }

        if (!$this->accountedFor) {
            $this->offenders[]    = $testId ?? '(no test — bootstrap or a shutdown handler)';
            $this->accountedFor   = true;
            $this->ownedByThisRun = true;
            foreach (array_diff(scandir($this->path) ?: [], ['.', '..']) as $name) {
                if (!in_array($name, $this->entries, true)) {
                    $this->entries[] = $name;
                }
            }
        }

        // Retried on every test rather than only on discovery. A file still open at that
        // moment, the runner's own session or a SQLite handle, blocks deletion on Windows, and
        // a root left standing looks already there to every later offender, so the first name
        // found would be the only name ever reported.
        //
        // It is guarded by ownership so the re-armed watch above can never delete somebody
        // else's directory. A developer's data root is not a finding, and a sibling process's
        // stray root is that sibling's evidence to report and remove.
        if ($this->ownedByThisRun && $this->removeTree($this->path)) {
            $this->accountedFor   = false;
            $this->ownedByThisRun = false;
        }
    }

    /** The finding, or null when the run left the checkout as it found it. */
    public function verdict(): ?StrayDataRootReport
    {
        // A late creation, from bootstrap, a shutdown handler or a detached child, is caught
        // here even though no test was ever observed holding the bag.
        $this->observe(null);

        if ($this->offenders === []) {
            return null;
        }

        return new StrayDataRootReport($this->path, $this->offenders, $this->entries, !is_dir($this->path));
    }

    private function removeTree(string $directory): bool
    {
        if (!is_dir($directory)) {
            return true;
        }

        // scandir rather than glob. glob skips dotfiles, and half-emptying a tree would leave
        // rmdir failing with no account of what is still in there.
        foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $name) {
            $entry = $directory . DIRECTORY_SEPARATOR . $name;
            if (is_dir($entry) && !is_link($entry)) {
                $this->removeTree($entry);
                continue;
            }
            @unlink($entry);
        }

        return @rmdir($directory);
    }
}
