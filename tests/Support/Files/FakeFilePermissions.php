<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Files\FilePermissions;
use App\Core\Files\PermissionState;
use App\Core\Utils\PathNormalizer;

/**
 * POSIX permissions for a host that has none, with the kernel's rules for who may change what.
 *
 * Files and folders exist on the real temp disk, and this holds their mode, owner and group.
 * A path it was not told about takes what a service with umask 0027 would have created: a
 * folder `0750` and a file `0640`, owned by the process, in the parent's group when the
 * parent carries the setgid bit and in the process's group otherwise. Only the owning account may
 * change a mode, and a group may only be set to one the process holds, as on Linux.
 */
final class FakeFilePermissions implements FilePermissions
{
    public bool $supported = true;

    /** @var array<string, PermissionState> */
    private array $states = [];

    /**
     * The inode each state belongs to, or null for a path set while absent. A path that now
     * holds another inode is another file, such as a replacement, and starts over.
     *
     * @var array<string, int|null>
     */
    private array $inodes = [];

    /** @var array<int, string> */
    private array $users = [];

    /** @var array<int, string> */
    private array $groups = [];

    /** @var array<string, true> */
    private array $unreadable = [];

    /** @var list<string> Every setGroup and setMode call, as `group <path> <gid>` or `mode <path> <octal>`. */
    public array $changes = [];

    /** @param list<int> $heldGroups The groups the process holds besides its own. */
    public function __construct(
        public readonly int $processUid = 900,
        public readonly int $processGid = 900,
        private array $heldGroups = [],
    ) {
        $this->users[$processUid] = 'tabularr';
        $this->groups[$processGid] = 'tabularr';
    }

    public function name(int $id, string $user, string $group): self
    {
        $this->users[$id] = $user;
        $this->groups[$id] = $group;

        return $this;
    }

    public function set(string $path, int $mode, int $uid, int $gid): self
    {
        $this->remember($path, new PermissionState($mode, $uid, $gid));

        return $this;
    }

    public function makeUnreadable(string $path, bool $unreadable = true): self
    {
        if ($unreadable) {
            $this->unreadable[self::key($path)] = true;
        } else {
            unset($this->unreadable[self::key($path)]);
        }

        return $this;
    }

    public function isSupported(): bool
    {
        return $this->supported;
    }

    /** A state set by {@see set()} answers even for a path not on disk. Any other needs the path. */
    public function stateOf(string $path): ?PermissionState
    {
        $key = self::key($path);
        clearstatcache(true, $path);
        if (isset($this->states[$key]) && ($this->inodes[$key] === null || $this->inodes[$key] === self::inode($path))) {
            return $this->states[$key];
        }

        if (!file_exists($path)) {
            return null;
        }

        return $this->remember($path, $this->created($path));
    }

    public function setGroup(string $path, int $gid): string
    {
        $this->changes[] = 'group ' . self::key($path) . ' ' . $gid;
        $state = $this->stateOf($path);
        if ($state === null) {
            return 'No such file or directory';
        }
        if ($state->uid !== $this->processUid || !in_array($gid, $this->processGroupIds(), true)) {
            return 'Operation not permitted';
        }

        // The kernel clears setgid when an unprivileged owner changes the group of a file.
        $mode = is_dir($path) ? $state->mode : $state->mode & ~02000;
        $this->remember($path, new PermissionState($mode, $state->uid, $gid));

        return '';
    }

    public function setMode(string $path, int $mode): string
    {
        $this->changes[] = 'mode ' . self::key($path) . ' ' . PermissionState::octal($mode);
        $state = $this->stateOf($path);
        if ($state === null) {
            return 'No such file or directory';
        }
        if ($state->uid !== $this->processUid) {
            return 'Operation not permitted';
        }

        $this->remember($path, new PermissionState($mode, $state->uid, $state->gid));

        return '';
    }

    public function userName(int $uid): string
    {
        return $this->users[$uid] ?? (string) $uid;
    }

    public function groupName(int $gid): string
    {
        return $this->groups[$gid] ?? (string) $gid;
    }

    public function processGroupIds(): array
    {
        return array_values(array_unique([$this->processGid, ...$this->heldGroups]));
    }

    public function canEnter(string $directory): bool
    {
        return is_dir($directory) && !isset($this->unreadable[self::key($directory)]);
    }

    /** What a process with umask 0027 leaves on a path it just created. */
    private function created(string $path): PermissionState
    {
        $parentPath = dirname($path);
        $parent = $parentPath === $path ? null : $this->stateOf($parentPath);
        $inherits = $parent !== null && ($parent->mode & 02000) !== 0;
        $gid = $inherits ? $parent->gid : $this->processGid;

        if (is_dir($path)) {
            return new PermissionState($inherits ? 02750 : 0750, $this->processUid, $gid);
        }

        return new PermissionState(0640, $this->processUid, $gid);
    }

    private function remember(string $path, PermissionState $state): PermissionState
    {
        $key = self::key($path);
        $this->states[$key] = $state;
        $this->inodes[$key] = self::inode($path);

        return $state;
    }

    private static function inode(string $path): ?int
    {
        $inode = @fileinode($path);

        return $inode === false || $inode === 0 ? null : $inode;
    }

    private static function key(string $path): string
    {
        return PathNormalizer::normalize($path);
    }
}
