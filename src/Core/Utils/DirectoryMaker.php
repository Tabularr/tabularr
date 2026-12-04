<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Files\FolderListing;
use App\Core\Process\WindowsLongPath;

/**
 * Creates a directory on demand, tolerating a concurrent creator.
 *
 * The only concern is that the directory exists before a caller writes into it. The
 * `mkdir() === false && !is_dir()` shape is what tolerates a race: two workers building
 * the same per-process temp or trash root can both try, and losing that race is not an
 * error, while a directory still absent afterwards is.
 *
 * The `@` on the mkdir is not noise. A CLI process boots through
 * `bin/_cli_bootstrap.php`, whose `set_error_handler` captures any unsuppressed warning or notice
 * as a BootError and calls `exit(1)`, and it is never restored, so it governs the whole
 * life of a task worker. An unsuppressed `mkdir(): File exists` from the lost race this
 * class exists to tolerate therefore kills the worker mid-job, the job is reconciled as
 * orphaned and reported `failed`, and the staging file it was writing is left behind.
 * {@see \App\Library\Scanner\EdgeHashProcessor} carries the same rule for the same
 * reason. Measured over SMB, where the client answers `is_dir()` from a cached negative
 * often enough that the race is routine.
 *
 * A failed create is retried once against a relisted parent. Over SMB the client answers
 * `is_dir()` and the create itself from a directory lease, so a parent another machine has
 * just changed can refuse a create the server would accept. Measured: a create failed on
 * `\host\share\XferTrash/Remux/<title>` seconds after another client emptied `XferTrash`,
 * and any trash root on a share a second machine also writes to reaches that state.
 * Listing the nearest existing ancestor is what drops the lease, and `clearstatcache()`
 * alone does not, because the stale answer belongs to the SMB client rather than to PHP.
 *
 * Each folder is opened in the spelling {@see WindowsLongPath::forPhp()} gives it, which is
 * how PHP reaches a Windows share path past MAX_PATH. Such a path is created one folder at a
 * time, each in its own spelling, because a share's root opens in no device spelling and a
 * recursive create would ask for the root in the spelling of the whole path.
 */
final class DirectoryMaker
{
    /**
     * @param (callable(string): (bool|string))|null $maker stands in for mkdir in tests, and
     *                                               answers true when it made the folder, or what
     *                                               the system said when it refused, or false
     * @param (callable(string): void)|null $relister stands in for the parent listing
     */
    public function __construct(
        private $maker = null,
        private $relister = null,
    ) {}

    public function ensureDirectoryExists(string $directory): void
    {
        if ($this->make($directory)) {
            return;
        }

        throw new \RuntimeException('Failed to create directory: ' . $directory);
    }

    /** Creates the directory and its parents, and returns whether it exists afterwards. */
    public function make(string $directory): bool
    {
        return $this->refusal($directory) === '';
    }

    /**
     * Creates the directory and its parents, and says why it does not exist afterwards, or ''
     * when it does. The reason names the folder the system refused and what the system said,
     * as "the system refused it: No such file or directory".
     */
    public function refusal(string $directory): string
    {
        if ($directory === '' || self::exists($directory)) {
            return '';
        }

        if ($this->create($directory) === '' || self::exists($directory)) {
            return '';
        }

        $this->relistNearestExistingAncestor($directory);

        $refusal = $this->create($directory);

        return $refusal === '' || self::exists($directory) ? '' : $refusal;
    }

    /**
     * Whether the directory exists now, in the spelling PHP opens it in. A create between two
     * calls can change the answer, which the impure tag tells PHPStan.
     *
     * @phpstan-impure
     */
    private static function exists(string $directory): bool
    {
        return is_dir(WindowsLongPath::forPhp($directory));
    }

    /** Creates the directory, and returns '' or the reason it was refused. */
    private function create(string $directory): string
    {
        if ($this->maker !== null) {
            $made = ($this->maker)($directory);
            if ($made === true) {
                return '';
            }

            return self::reason($directory, $directory, is_string($made) ? $made : '');
        }

        if (WindowsLongPath::forPhp($directory) === $directory) {
            error_clear_last();

            return @mkdir($directory, 0777, true) ? '' : self::reason($directory, $directory, self::lastError());
        }

        return $this->createFolderByFolder($directory);
    }

    /** Creates each missing folder from the topmost down, each in the spelling PHP opens it in. */
    private function createFolderByFolder(string $directory): string
    {
        $missing = [];
        $path = $directory;
        for ($depth = 0; $depth < 64 && !self::exists($path); $depth++) {
            $missing[] = $path;
            $parent = \dirname($path);
            if ($parent === $path) {
                break;
            }
            $path = $parent;
        }

        foreach (array_reverse($missing) as $folder) {
            $phpPath = WindowsLongPath::forPhp($folder);
            error_clear_last();
            if (!@mkdir($phpPath, 0777) && !is_dir($phpPath)) {
                return self::reason($directory, $folder, self::lastError());
            }
        }

        return '';
    }

    /** What the last suppressed warning said, without PHP's `mkdir(): ` prefix. */
    private static function lastError(): string
    {
        $message = error_get_last()['message'] ?? '';

        return trim((string) preg_replace('/^mkdir\(\): /', '', $message));
    }

    /** "the system refused it: <said>", naming `$refused` when it is a parent of `$directory`. */
    private static function reason(string $directory, string $refused, string $said): string
    {
        $reason = 'the system refused ' . ($refused === $directory ? 'it' : $refused);

        return $said === '' ? $reason : $reason . ': ' . $said;
    }

    /**
     * Reads the closest directory that does exist, so the client drops its lease on it.
     *
     * The listing is the point and the result is discarded. The walk stops at the first
     * existing ancestor, because that is the one holding the stale answer, and it is
     * bounded so a path that never resolves cannot spin.
     */
    private function relistNearestExistingAncestor(string $directory): void
    {
        if ($this->relister !== null) {
            ($this->relister)($directory);
            return;
        }

        clearstatcache();

        $path = $directory;
        for ($depth = 0; $depth < 32; $depth++) {
            $parent = \dirname($path);
            if ($parent === '' || $parent === $path) {
                return;
            }
            if (is_dir(WindowsLongPath::forPhp($parent))) {
                @FolderListing::scan(WindowsLongPath::forPhp($parent));
                return;
            }
            $path = $parent;
        }
    }
}
