<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Files\FilesystemLink;
use App\Core\Process\WindowsLongPath;

/**
 * A directory walk that opens each folder of a Windows share in the spelling PHP opens past
 * MAX_PATH, `//./UNC/server/share/...`, and every other folder as given.
 *
 * The switch happens on the descent, because a share's own root opens in no device spelling
 * and its folders do. A folder that does not open in the device spelling is opened as given,
 * so a PHP build without it walks as before. {@see WindowsLongPath::fromPhp()} turns an
 * emitted path back into the stored spelling.
 *
 * A directory symlink and a junction have children, so the walk can enter a linked folder.
 * The walk decides each one before the descent. See docs/LIBRARY_SCAN_CONTRACT.md "A linked
 * folder is walked under one path".
 */
final class LongPathDirectoryIterator extends \RecursiveDirectoryIterator
{
    /**
     * The walk of `$path`, opened in the device spelling when that opens.
     *
     * @throws \UnexpectedValueException When the directory opens in neither spelling.
     */
    public static function open(string $path, int $flags): self
    {
        $phpPath = WindowsLongPath::forPhp($path, limit: 0);
        if ($phpPath !== $path) {
            // Not swallowed: the open below throws the same failure when the folder opens in
            // neither spelling, and the walk reports it.
            try {
                return new self($phpPath, $flags);
                // @phpstan-ignore catch.swallowedException
            } catch (\UnexpectedValueException) {
                // A share root, or a PHP that opens no device spelling, is walked as given.
            }
        }

        return new self($path, $flags);
    }

    /**
     * Whether `$path` is a link to a folder: a symbolic link whose target is a folder, or a
     * junction, whose target may be gone. A dangling symbolic link answers false, because
     * nothing on disk says whether it named a folder or a file.
     */
    public static function isLinkedFolder(string $path): bool
    {
        return is_link($path) ? is_dir($path) : self::isJunction($path);
    }

    /**
     * Whether `$path` is a Windows junction, live or dangling.
     *
     * After any `lstat()` of a junction, `is_dir()` answers false for it from PHP's stat cache,
     * so a junction is told by {@see FilesystemLink} rather than by `is_dir()`.
     */
    public static function isJunction(string $path): bool
    {
        return !@is_link($path) && FilesystemLink::isLink($path);
    }

    #[\Override]
    public function hasChildren(bool $allowLinks = false): bool
    {
        if (parent::hasChildren($allowLinks)) {
            return true;
        }
        $current = $this->current();

        return $current instanceof \SplFileInfo && self::isLinkedFolder($current->getPathname());
    }

    #[\Override]
    public function getChildren(): \RecursiveDirectoryIterator
    {
        return self::open($this->getPathname(), $this->getFlags());
    }

    /**
     * The entry in the device spelling when its folder was opened as given, as a share's root
     * is. PHP stats a share entry past MAX_PATH only in that spelling, so a folder directly
     * under the root would otherwise read as a file of 0 bytes.
     */
    #[\Override]
    public function current(): \SplFileInfo|\FilesystemIterator|string
    {
        $current = parent::current();
        if (!$current instanceof \SplFileInfo) {
            return $current;
        }
        $pathname = $current->getPathname();
        $phpPath = WindowsLongPath::forPhp($pathname, limit: 0);

        return $phpPath === $pathname ? $current : new \SplFileInfo($phpPath);
    }
}
