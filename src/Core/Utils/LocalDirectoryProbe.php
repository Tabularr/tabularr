<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * Whether there is a directory at a path, and if not why not, with the filesystem as an
 * injectable collaborator so a caller that needs that answer can be tested without one.
 *
 * The answer alone is half of what a caller wants. `is_dir()` returning false covers a
 * missing folder and a whole drive this process cannot see, and on a Windows service,
 * whose logon session holds none of the interactive user's mapped drives, the second is
 * the common one. {@see PathReachability} knows how to tell them apart, and this pairs the
 * two so a caller asks once.
 *
 * It is a class rather than a static helper because its callers are worth testing against
 * a pinned filesystem, and a test that probes the real disk asserts on the machine it
 * happens to run on. It is not final, so it can be mocked.
 *
 * Nothing is cached here. The container is long-lived under FrankenPHP worker mode, so a
 * memo on this object would answer a question about the filesystem as it was at an earlier
 * request, which is the case where a share coming back must be observable. A caller that
 * probes the same path repeatedly within one operation caches for that operation's
 * lifetime and no longer.
 */
class LocalDirectoryProbe
{
    /** @var \Closure(string): bool */
    private readonly \Closure $isDir;

    /**
     * @param (\Closure(string): bool)|null $isDir Whether one path opens as a directory.
     *        It is the same seam {@see PathReachability} and {@see DriveLetterResolver}
     *        take, for the same reason: the rule this class applies before asking, the
     *        slash a bare drive letter needs, is not observable in the answer on a host
     *        where `X:` and `X:/` agree, which is every host whose current directory on `X`
     *        is that drive's root. Injecting the question lets a test assert what was
     *        asked. It is optional, so PHP-DI autowires this class unchanged, because it
     *        skips an optional parameter it has no definition for.
     */
    public function __construct(?\Closure $isDir = null)
    {
        $this->isDir = $isDir ?? static fn(string $path): bool => is_dir($path);
    }

    /**
     * Whether this path opens as a directory from this process.
     *
     * The trailing slash on a bare drive letter matters. `is_dir('Z:')` asks about the
     * current directory on drive Z, which is a different question and answers false for a
     * drive that is mounted.
     */
    public function exists(string $path): bool
    {
        $probe = trim($path);
        if ($probe === '') {
            return false;
        }

        if (preg_match('#^[A-Za-z]:$#', $probe) === 1) {
            $probe .= '/';
        }

        return ($this->isDir)($probe);
    }

    /**
     * Why a path that did not open is out of reach, or `''` when there is nothing to add
     * beyond "it is not there".
     *
     * Callers pass a path {@see exists()} has already refused. This never re-probes the
     * path itself, only the root above it, which matters on an unreachable share where
     * every probe pays a network timeout.
     */
    public function unreachableReason(string $path): string
    {
        return PathReachability::explain($path);
    }
}
