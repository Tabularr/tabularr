<?php

declare(strict_types=1);

namespace App\Backup\LibraryList;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\Files\VolumeIdentity;
use App\Core\Utils\PathNormalizer;
use App\Library\Access\LibraryPathGuard;

/**
 * Where library lists go, and what is wrong with a folder for them.
 *
 * A folder inside a library is refused, because a scan would index the lists as library
 * files and a scan never has its library written into. A folder on the disk of the data
 * root or of the backup directory draws a warning, because one failure of that disk takes
 * the database, its backups and the lists together.
 */
final class LibraryListFolder
{
    public function __construct(
        private readonly Config $config,
        private readonly LibraryPathGuard $libraryPathGuard,
        private readonly VolumeIdentity $volumes = new VolumeIdentity(),
    ) {}

    /** The configured folder, or `library-lists` under the data root when the setting is blank. */
    public function path(): string
    {
        $configured = trim($this->config->fileSettingString('library_list_dir'));

        return $configured !== '' ? PathNormalizer::normalize($configured) : AppDataRoot::libraryListDir();
    }

    /** Whether the setting is blank, so the folder is the data root's own. */
    public function isDefault(): bool
    {
        return trim($this->config->fileSettingString('library_list_dir')) === '';
    }

    /** Why `$path` cannot hold library lists, or null when it can. */
    public function refusal(string $path): ?string
    {
        if (trim($path) === '' || !$this->libraryPathGuard->isInsideLibrary($path)) {
            return null;
        }

        return 'The Library List Folder is inside a library, where a scan would list the exports as library files. Choose a folder outside every library.';
    }

    /** A warning when `$path` shares a disk with the data root or the backup directory, or null. */
    public function sameDiskWarning(string $path): ?string
    {
        if (trim($path) === '') {
            return null;
        }
        $volume = $this->volumes->of($path);
        if ($volume === null) {
            return null;
        }
        if ($volume === $this->volumes->of(AppDataRoot::resolve())) {
            return 'This folder is on the same disk as the database. A failure of that disk takes both.';
        }
        if ($volume === $this->volumes->of($this->config->getDbBackupDir())) {
            return 'This folder is on the same disk as the backups. A failure of that disk takes both.';
        }

        return null;
    }
}
