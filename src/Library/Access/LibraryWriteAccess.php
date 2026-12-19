<?php

declare(strict_types=1);

namespace App\Library\Access;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Files\AppDirectories;
use App\Core\Files\AppFileBoundary;
use App\Core\Files\DirectoryWriteAccess;
use App\Core\Files\WriteBoundary;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteRefusal;
use App\Core\Files\WriteVerdict;
use App\Core\Platform\HostPlatform;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathGuard;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;

/**
 * The one implementation of {@see WritePolicy}, deciding whether the app may write a path.
 *
 * The order is fixed. {@see AppFileBoundary} refuses first, whatever else applies. Then an app
 * directory is always writable, then the general setting, then the owning library path's own
 * access, then what the last write probe of that path found.
 * Global read only wins, so a path's own setting matters only while the general setting is
 * "Read and write", and the probe matters only while both allow a write.
 *
 * The two library steps are in that order because one is a choice and the other is a fault.
 * A user who set a library to read only has nothing to fix, so telling them their share
 * refuses writes would send them after a problem they created deliberately.
 *
 * See docs/LIBRARY_ACCESS.md "The decision order" and docs/HEALTH.md for the rules this
 * encodes.
 */
final class LibraryWriteAccess implements WritePolicy
{
    private readonly HostPlatform $platform;

    public function __construct(
        private readonly Config               $config,
        private readonly LibraryRegistry      $libraryRegistry,
        private readonly DirectoryWriteAccess $directoryWriteAccess,
        private readonly VersionedCache       $cache,
        ?HostPlatform                         $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    #[\Override]
    public function isReadOnly(): bool
    {
        // fileSettingBool, never settingBool. The key is store=file, and settingBool() on a
        // store=file key returns the registry default whatever config.json says, which here
        // would report read only on every install that had turned it off.
        return $this->config->fileSettingBool('library_read_only');
    }

    #[\Override]
    public function verdictFor(string $path): WriteVerdict
    {
        $boundary = $this->writeBoundary()->refusal($path);
        if ($boundary !== null) {
            return WriteVerdict::refused(WriteRefusal::AppFiles, $boundary);
        }

        if (AppDirectories::contains($this->config, $path)) {
            return WriteVerdict::allowed();
        }

        if ($this->isReadOnly()) {
            return WriteVerdict::refused(WriteRefusal::GlobalReadOnly, WritePolicy::GLOBAL_READ_ONLY_MESSAGE);
        }

        // A work folder is asked as a library is, so its own access and its probe record
        // apply. Neither is set on a work folder the app created, and a hand-edited one keeps
        // what its entry says.
        $libraryPath = $this->libraryRegistry->findLibraryOrWorkFolderPathForPath($path);
        if ($libraryPath === null) {
            return WriteVerdict::allowed();
        }

        if ($libraryPath->readOnly) {
            return WriteVerdict::refused(
                WriteRefusal::LibraryReadOnly,
                WritePolicy::LIBRARY_READ_ONLY_START . PathNormalizer::forDisplay($libraryPath->path)
                . '. Change its access in ' . NameMark::of(SettingsPath::Libraries->value) . '.',
            );
        }

        // What the last probe of this library root found, which is a lookup in a record the
        // scan wrote and never a probe of its own. Null covers a root that probed writable,
        // one nothing has measured, one whose probe was skipped, and one whose record could
        // not be read, so a library nobody has scanned is writable rather than refused. See
        // {@see \App\Core\Files\DirectoryWriteProbeRepository}.
        $detail = $this->directoryWriteAccess->notWritableDetail($libraryPath->path);
        if ($detail !== null) {
            return WriteVerdict::refused(
                WriteRefusal::LibraryNotWritable,
                sprintf(
                    WritePolicy::NOT_WRITABLE_START . '%s%s Fix the ownership and permissions, or mark'
                    . ' this library read only in ' . NameMark::of(SettingsPath::Libraries->value) . '.',
                    PathNormalizer::forDisplay($libraryPath->path),
                    $detail === '' ? '.' : ': ' . $detail . '.',
                ),
            );
        }

        return WriteVerdict::allowed();
    }

    #[\Override]
    public function inPlaceVerdictFor(string $path): WriteVerdict
    {
        $spelled = $this->verdictFor($path);
        if ($spelled->isRefused()) {
            return $spelled;
        }
        $real = $this->landingPathOf($path);
        if ($real === false) {
            // A file that is not there fails the edit on its own, with the tool's own words.
            return file_exists(WindowsLongPath::forPhp($path))
                ? WriteVerdict::refused(WriteRefusal::OutsideLibraries, PathNormalizer::forDisplay($path)
                    . ' leads to a place Tabularr cannot name, so Tabularr does not edit it in place.')
                : $spelled;
        }

        if ($this->isInInPlaceAppDirectory($real)) {
            $boundary = $this->writeBoundary()->refusal($real);

            return $boundary === null ? WriteVerdict::allowed() : WriteVerdict::refused(WriteRefusal::AppFiles, $boundary);
        }

        $owned = $this->librarySpellingOf($real);
        if ($owned === null) {
            return WriteVerdict::refused(WriteRefusal::OutsideLibraries, PathNormalizer::equalsOnDisk($real, $path)
                ? PathNormalizer::forDisplay($path) . ' is outside every library, so Tabularr does not edit it in place.'
                : PathNormalizer::forDisplay($path) . ' is a link to ' . PathNormalizer::forDisplay($real)
                    . ', which is outside every library, so Tabularr does not edit it in place.');
        }

        // The edit lands at the real path, which may sit in another library with its own access.
        return $this->verdictFor($owned);
    }

    #[\Override]
    public function placementVerdictFor(string $path): WriteVerdict
    {
        $spelled = $this->verdictFor($path);
        if ($spelled->isRefused()) {
            return $spelled;
        }
        $existing = self::existingFolderOf($path);
        if ($existing === null) {
            // No folder of the path is there, so the write fails on its own.
            return $spelled;
        }
        [$folder, $below] = $existing;
        $landing = $this->landingPathOf($folder);
        if ($landing === false) {
            return WriteVerdict::refused(WriteRefusal::OutsideLibraries, PathNormalizer::forDisplay($folder)
                . ' leads to a place Tabularr cannot name, so Tabularr writes nothing there.');
        }
        if (PathNormalizer::equalsOnDisk($landing, $folder)) {
            return $spelled;
        }

        $real = rtrim(PathNormalizer::normalize($landing), '/') . $below;
        if ($this->isInAppDirectory($real)) {
            $boundary = $this->writeBoundary()->refusal($real);

            return $boundary === null ? WriteVerdict::allowed() : WriteVerdict::refused(WriteRefusal::AppFiles, $boundary);
        }
        $owned = $this->librarySpellingOf($real, $path);
        if ($owned !== null) {
            // The entry lands at the real path, which may sit in another library with its own access.
            return $this->verdictFor($owned);
        }

        // A folder outside every library that leads outside every library is no library's either.
        return $this->libraryRegistry->findLibraryOrWorkFolderPathForPath($path) === null
            ? $spelled
            : WriteVerdict::refused(WriteRefusal::OutsideLibraries, PathNormalizer::forDisplay($path) . ' is in a linked folder that leads to '
                . PathNormalizer::forDisplay($landing) . ', which is outside every library, so Tabularr writes nothing there.');
    }

    /**
     * The deepest folder of $path that exists, and the rest of $path below it, or null when none
     * does. A share's own root is the highest folder asked, because a drive's root above it is not
     * the share's.
     *
     * @return array{string, string}|null
     */
    private static function existingFolderOf(string $path): ?array
    {
        $normalized = PathNormalizer::normalize($path);
        $folder = PathNormalizer::normalize(dirname($normalized));
        $below = '/' . basename($normalized);
        while (!is_dir(WindowsLongPath::forPhp($folder))) {
            $parent = PathNormalizer::normalize(dirname($folder));
            if ($parent === $folder || $parent === '' || preg_match('~\A//[^/]+/[^/]+\z~', $folder) === 1) {
                return null;
            }
            $below = '/' . basename($folder) . $below;
            $folder = $parent;
        }

        return [$folder, $below];
    }

    /** Whether an app directory holds $real, by its configured spelling or by where it lands. */
    private function isInAppDirectory(string $real): bool
    {
        if (AppDirectories::contains($this->config, $real)) {
            return true;
        }
        foreach (AppDirectories::ownedPaths($this->config) as $directory) {
            $landing = $this->landingPathOf($directory);
            if ($landing !== false && PathGuard::isAllowed($real, [$landing])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the temp or the transcode directory holds $real, by its configured spelling or by
     * where it lands. These two are the only app directories an edit in place reaches.
     */
    private function isInInPlaceAppDirectory(string $real): bool
    {
        foreach (AppDirectories::inPlaceEditPaths($this->config) as $directory) {
            $landing = $this->landingPathOf($directory);
            if (PathGuard::isAllowed($real, $landing === false ? [$directory] : [$directory, $landing])) {
                return true;
            }
        }

        return false;
    }

    /**
     * $real as the library or work folder holding it spells it, or null when none holds it.
     *
     * A root holds it by its configured spelling or by where the root lands, so a library whose
     * root is a link, or on a mapped or substituted drive whose final path spells another name,
     * still holds its files, and its own access then decides. The root that holds `$spelled` is
     * asked first, because a mapped drive's every path lands under it.
     */
    private function librarySpellingOf(string $real, string $spelled = ''): ?string
    {
        if ($this->libraryRegistry->findLibraryOrWorkFolderPathForPath($real) !== null) {
            return $real;
        }

        $first = $spelled === '' ? null : $this->libraryRegistry->findLibraryOrWorkFolderPathForPath($spelled);
        $paths = $first === null ? [] : [$first];
        foreach ($this->libraryRegistry->getLibrariesAndWorkFolders() as $library) {
            foreach ($library->paths as $libraryPath) {
                if ($libraryPath !== $first) {
                    $paths[] = $libraryPath;
                }
            }
        }
        foreach ($paths as $libraryPath) {
            $root = $this->landingPathOf($libraryPath->path);
            if ($root !== false && PathGuard::isAllowed($real, [$root])) {
                $below = substr(PathNormalizer::normalize($real), strlen(PathNormalizer::normalize($root)));

                return PathNormalizer::normalize($libraryPath->path) . $below;
            }
        }

        return null;
    }

    /** The path a write to $path reaches with every link resolved, by {@see PathNormalizer::landingPath()}. */
    private function landingPathOf(string $path): string|false
    {
        return PathNormalizer::landingPath($path, $this->platform);
    }

    /**
     * The folders {@see AppFileBoundary::writeRefusal()} reads, kept under the key of their inputs.
     * Building them reads the environment and normalizes every folder on PATH, which cost a
     * table about 130 µs a row on Windows when each row built its own.
     */
    private function writeBoundary(): WriteBoundary
    {
        return $this->cache->get(
            CacheNamespace::WRITE_BOUNDARY,
            AppFileBoundary::writeBoundaryKey($this->config),
            fn(): WriteBoundary => AppFileBoundary::writeBoundary($this->config),
        );
    }
}
