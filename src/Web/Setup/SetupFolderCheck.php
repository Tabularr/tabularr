<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Files\AppFileBoundary;
use App\Core\Files\DiskOps;
use App\Core\Files\DiskQuestions;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;

/**
 * The path check of the Libraries step: whether a folder is there, and how many files it holds.
 *
 * The folder is asked about through {@see UnreachableRootGuard}, so a share that is asleep
 * answers Silent after the patience. The files are counted in a child that is ended once its
 * time is up, because the walk may meet a mount inside the folder that never answers. The
 * count reads and never writes.
 */
class SetupFolderCheck
{
    /** How long one folder's files are counted before the count says More than. */
    public const float COUNT_SECONDS = 2.0;

    public function __construct(
        private readonly UnreachableRootGuard $rootGuard,
        private readonly DiskQuestions        $disk,
        private readonly LibraryRegistry      $libraryRegistry,
        private readonly Config               $config,
    ) {}

    /**
     * @param bool $forNewPath true for a folder the user chose, which a configured library
     *        path must not overlap
     * @param float $countSeconds how long the files are counted, {@see COUNT_SECONDS} unless a
     *        caller that counts several folders shares that time between them
     */
    public function check(string $path, bool $forNewPath, float $countSeconds = self::COUNT_SECONDS): FolderCheck
    {
        if (!PathNormalizer::isAbsolute($path)) {
            return new FolderCheck(FolderState::Found, refusal: 'Enter the full path of a folder.');
        }
        $stat = $this->rootGuard->stat($path);
        if ($stat === null) {
            return new FolderCheck(FolderState::Silent);
        }
        if ($stat === false) {
            return new FolderCheck(FolderState::Missing);
        }
        if ($stat['type'] !== 'dir') {
            return new FolderCheck(FolderState::Found, refusal: 'That is a file, not a folder.');
        }

        $refusal = AppFileBoundary::folderRefusal($path, $this->config) ?? ($forNewPath ? $this->configuredOverlap($path) : '');
        if ($refusal !== '') {
            return new FolderCheck(FolderState::Found, refusal: $refusal);
        }

        return $this->counted($path, $countSeconds);
    }

    /** The folder with its file count, or what the count could not do. */
    private function counted(string $path, float $countSeconds): FolderCheck
    {
        $asked = $this->disk->ask(
            ['' => [[DiskOps::COUNT, WindowsLongPath::forPhp($path), (int) ($countSeconds * 1000)]]],
            false,
            $countSeconds + SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS,
        );
        $count = $asked['']['answers'][0] ?? null;
        if ($count === false) {
            return new FolderCheck(FolderState::Found, refusal: 'Tabularr cannot open this folder.');
        }
        if (!is_array($count) || !is_int($count['files'] ?? null)) {
            return new FolderCheck(FolderState::Found, 0, false);
        }

        return new FolderCheck(FolderState::Found, $count['files'], ($count['complete'] ?? false) === true);
    }

    /** The sentence naming the library whose path overlaps `$path`, or '' when none does. */
    private function configuredOverlap(string $path): string
    {
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $libraryPath) {
                if (PathNormalizer::pathsOverlap($libraryPath->path, $path)) {
                    return 'This folder overlaps ' . $libraryPath->path . ', which the library ' . $library->name . ' holds.';
                }
            }
        }

        return '';
    }
}
