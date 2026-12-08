<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

/**
 * Asks {@see SharedCopyGuard} again at each request of a started worker, as a `php -S` preview
 * asks at each start.
 *
 * A worker under FrankenPHP starts once and serves every later request from that start, so the
 * main checkout can bring the shared copy past a worktree's code while the worktree's worker keeps
 * serving it. The watch reads the copy's two schema versions at each request, which costs one
 * read-only open of each file, and asks the guard again only when they, or the modification times
 * of the step files an older copy is compared by, changed since the last answer. Nothing reads a
 * step file's contents or runs git while both stay the same.
 */
final class SharedCopyWatch
{
    /** What the last answer was given for: the schemas, and the step files' times for an older copy. */
    private ?string $answeredFor = null;

    /** The last answer, a refusal or null. */
    private ?string $answer = null;

    /** @var list<string>|null The step files of this code, read once. */
    private ?array $stepFiles = null;

    public function __construct(
        private readonly SharedCopyGuard $guard,
        private readonly string $dataRoot,
        private readonly string $codeRoot,
        private readonly string $mainPath,
        private readonly string $ownPath,
    ) {}

    /** Why this request must not use the shared copy, or null when it may. */
    public function refusal(): ?string
    {
        $versions = $this->guard->versions($this->mainPath);
        $settled = SharedCopyGuard::isNewer($versions) || SharedCopyGuard::matches($versions);
        $key = serialize([$versions, $settled ? [] : $this->stepTimes()]);
        if ($key !== $this->answeredFor) {
            $this->answer = $this->guard->refusalFor($this->dataRoot, $this->codeRoot, $this->mainPath, $this->ownPath, $versions);
            $this->answeredFor = $key;
        }

        return $this->answer;
    }

    /**
     * The modification time of each step file, which a merge into the worktree changes.
     *
     * @return list<int|false>
     */
    private function stepTimes(): array
    {
        $this->stepFiles ??= array_values(SharedCopyGuard::stepFiles());
        $times = [];
        foreach ($this->stepFiles as $file) {
            clearstatcache(true, $file);
            $times[] = @filemtime($file);
        }

        return $times;
    }
}
