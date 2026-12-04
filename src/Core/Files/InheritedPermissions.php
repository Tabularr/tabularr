<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\Config;
use App\Core\Utils\PathNormalizer;

/**
 * The permissions a file or folder the app creates outside the data root takes from the
 * folder it lands in.
 *
 * A new folder takes the group and the mode of its parent, setgid bit included. A new file
 * takes the group of its folder and the folder's mode without the execute bits, so a `2775`
 * folder gets `0664` files and a `0755` folder gets `0644` ones. A file that replaces another
 * keeps the replaced file's group and permission bits. A library file the app only renames
 * keeps its own, the way `mv` does.
 *
 * This is what lets every member of the group that owns a library change what the app
 * writes there, while the service's umask keeps protecting the data root, where the
 * database and the credentials live. There is no setting, because the folder already says
 * what the person who made it wants.
 *
 * A group or mode the account cannot set never stops a write. The setter returns a sentence
 * naming what it could not set, and an empty string when everything took. Only
 * {@see FileTransfer} and the hard-link probe of {@see DeviceIdentity} call it.
 */
final class InheritedPermissions
{
    public function __construct(
        private readonly FilePermissions $permissions,
        private readonly Config          $config,
    ) {}

    /**
     * The state a file about to be replaced should leave to its successor, or null when it
     * is not a file or the rule does not apply there.
     */
    public function stateToKeep(string $path): ?PermissionState
    {
        if (!$this->appliesAt($path) || !is_file($path)) {
            return null;
        }

        return $this->permissions->stateOf($path);
    }

    /** Gives a folder the app created the group and mode of its parent. */
    public function settleNewFolder(string $folder): string
    {
        if (!$this->appliesAt($folder)) {
            return '';
        }

        $parent = $this->permissions->stateOf(dirname($folder));
        if ($parent === null) {
            return sprintf('Could not read the permissions of %s, so %s keeps the ones it was created with.', dirname($folder), $folder);
        }

        return $this->apply($folder, $parent->gid, $parent->mode & 07777);
    }

    /**
     * Gives a file the app placed the group and mode its folder implies, or those of the file
     * it replaced when there was one.
     */
    public function settlePlacedFile(string $file, ?PermissionState $replaced): string
    {
        if (!$this->appliesAt($file)) {
            return '';
        }

        if ($replaced !== null) {
            return $this->apply($file, $replaced->gid, $replaced->mode & 0777);
        }

        $folder = $this->permissions->stateOf(dirname($file));
        if ($folder === null) {
            return sprintf('Could not read the permissions of %s, so %s keeps the ones it was created with.', dirname($file), $file);
        }

        return $this->apply($file, $folder->gid, $folder->mode & 0666);
    }

    /**
     * Whether a file is one the app wrote and has not placed yet.
     *
     * Such a file sits in an output temp folder, under the data root, or in the configured
     * working directory. Anything else is a file a person put in a library, and a rename
     * leaves its permissions alone.
     */
    public function isAppWritten(string $path): bool
    {
        if (TempDirectoryNames::isInsideOutputTemp($path)) {
            return true;
        }

        $dataRoot = $this->config->getDataDir();
        if ($dataRoot !== '' && PathNormalizer::isAncestorOrEqualOnDisk($dataRoot, $path)) {
            return true;
        }

        if (TempPlacement::fromSetting($this->config->fileSettingString('temp_placement')) !== TempPlacement::Custom) {
            return false;
        }
        $workingDirectory = trim($this->config->fileSettingString('temp_dir'));

        return $workingDirectory !== '' && PathNormalizer::isAncestorOrEqualOnDisk($workingDirectory, $path);
    }

    /** Whether the rule governs `$path`: a POSIX host, and a path outside the data root. */
    private function appliesAt(string $path): bool
    {
        if (!$this->permissions->isSupported()) {
            return false;
        }

        $dataRoot = $this->config->getDataDir();

        return $dataRoot === '' || !PathNormalizer::isAncestorOrEqualOnDisk($dataRoot, $path);
    }

    /**
     * Sets the group first and the mode second, because changing the group of a file clears
     * its setgid bit. Each is skipped when it already holds.
     */
    private function apply(string $path, int $gid, int $mode): string
    {
        $current = $this->permissions->stateOf($path);
        if ($current === null) {
            return sprintf('Could not read the permissions of %s after writing it.', $path);
        }

        $failures = [];
        if ($current->gid !== $gid) {
            $reason = $this->permissions->setGroup($path, $gid);
            if ($reason !== '') {
                $failures[] = sprintf('Could not set the group of %s to %s: %s.', $path, $this->permissions->groupName($gid), $reason);
            } else {
                $current = $this->permissions->stateOf($path) ?? $current;
            }
        }

        if ($current->mode !== $mode) {
            $reason = $this->permissions->setMode($path, $mode);
            if ($reason !== '') {
                $failures[] = sprintf('Could not set the mode of %s to %s: %s.', $path, PermissionState::octal($mode), $reason);
            }
        }

        return implode(' ', $failures);
    }
}
