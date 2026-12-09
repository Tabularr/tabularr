<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

/**
 * Reads the shared database copy's schemas at each request of a started worker on a data root that
 * holds {@see SharedCopyGuard::MARKER_FILE_NAME}, so the worker meets a copy that changed since its
 * start as its next start would.
 *
 * A worker under FrankenPHP starts once and serves every later request from that start. The copy
 * can change under it in two ways. The main checkout can bring it past a worktree's code, which
 * {@see refusal()} then holds, as a `php -S` preview is held at its next start. And a person can
 * swap in an older copy, which {@see isBehind()} says, so the worker starts again and brings the
 * copy up the way its own start would: the main checkout's with every step, and a worktree's only
 * when develop has every one of its steps, which the guard decides first.
 *
 * The watch reads the copy's two schema versions at each request, which costs one read-only open
 * of each file, and asks the guard again only when they, or the modification times of the step
 * files an older copy is compared by, changed since the last answer. Nothing reads a step file's
 * contents or runs git while both stay the same, and the code the marker names is never held, so
 * it reads only the versions.
 */
final class SharedCopyWatch
{
    /** What the last answer was given for: the schemas, and the step files' times for an older copy. */
    private ?string $answeredFor = null;

    /** The last answer, a refusal or null. */
    private ?string $answer = null;

    /** @var array{main: ?int, runtime: ?int}|null The schemas the last request read. */
    private ?array $versions = null;

    /** @var list<string>|null The step files of this code, read once. */
    private ?array $stepFiles = null;

    /**
     * @param bool $held Whether this code is held on the data root, because the marker names
     *                   another checkout and this code is a git checkout.
     */
    public function __construct(
        private readonly string $dataRoot,
        private readonly string $codeRoot,
        private readonly string $mainPath,
        private readonly string $ownPath,
        private readonly bool $held = true,
    ) {}

    /** Why this request must not use the shared copy, or null when it may, as `$guard` decides. */
    public function refusal(SharedCopyGuard $guard): ?string
    {
        $versions = $guard->versions($this->mainPath);
        $this->versions = $versions;
        if (!$this->held) {
            return null;
        }
        $settled = SharedCopyGuard::isNewer($versions) || SharedCopyGuard::matches($versions);
        $key = serialize([$versions, $settled ? [] : $this->stepTimes()]);
        if ($key !== $this->answeredFor) {
            $this->answer = $guard->refusalFor($this->dataRoot, $this->codeRoot, $this->mainPath, $this->ownPath, $versions);
            $this->answeredFor = $key;
        }

        return $this->answer;
    }

    /**
     * Whether the copy the last {@see refusal()} read is older than this code, in either schema,
     * and newer in neither, so a started worker brings it up before it serves it. A schema that
     * could not be read is left to the start that reads the files.
     */
    public function isBehind(): bool
    {
        $versions = $this->versions;
        if ($versions === null || SharedCopyGuard::isNewer($versions)) {
            return false;
        }

        return ($versions['main'] !== null && $versions['main'] < SchemaMigrator::SCHEMA_VERSION)
            || ($versions['runtime'] !== null && $versions['runtime'] < RuntimeSchemaMigrator::SCHEMA_VERSION);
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
